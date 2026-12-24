<?php

namespace App\Services;

use App\Models\Advance;
use App\Models\Expense;
use App\Models\RealisasiItem;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * Satu aturan uang masuk dan uang keluar untuk semua layar (Analytics,
 * Payment Dashboard): masuk = transaksi masuk rekening menurut tanggal bayar,
 * keluar = nota menurut tanggal struk. Plafon advance dan status bayar tidak
 * dipakai.
 */
class MoneyFlow
{
    /**
     * Uang masuk per tanggal bayar pada rentang itu: transaksi masuk rekening
     * (pembayaran klien, setoran, bunga), kecuali sisa advance yang dikembalikan:
     * uang keluar dihitung dari nota, jadi sisa advance bukan pemasukan.
     *
     * @return Collection<int, array{date: ?string, amount: float, client: bool}>
     */
    public static function inLines(ReportPeriod $range): Collection
    {
        return $range->apply(Transaction::query(), 'transaction_date')
            ->where('type', 'in')
            ->where(fn ($query) => $query->whereNull('reference_type')->orWhere('reference_type', '!=', 'advance_return'))
            ->get(['transaction_date', 'amount', 'reference_type'])
            ->map(fn (Transaction $transaction) => [
                'date'   => $transaction->transaction_date?->toDateString(),
                'amount' => (float) $transaction->amount,
                'client' => $transaction->reference_type === 'invoice',
            ]);
    }

    /**
     * Uang keluar per tanggal struk pada rentang itu, dari nota: satu baris per
     * expense (semua status kecuali ditolak, sebesar nominal notanya) dan satu
     * per item realisasi advance.
     *
     * @return Collection<int, array{type: string, date: ?string, amount: float, category: string, project: string, person: string, items: array}>
     */
    public static function outLines(ReportPeriod $range): Collection
    {
        $expenses = $range->apply(Expense::with('user', 'project.deal', 'itemExpenses'), 'submission_date')
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'Ditolak'))
            ->get()
            ->map(fn (Expense $expense) => [
                'id'       => $expense->id,
                'type'     => 'expense',
                'date'     => $expense->submission_date?->toDateString(),
                'amount'   => (float) $expense->amount,
                'category' => $expense->category ?: 'Tanpa kategori',
                'project'  => \App\Helpers\ClientLabel::project($expense->project),
                'person'   => $expense->user?->fullName ?? 'Tanpa nama',
                'items'    => $expense->itemExpenses->map(fn ($item) => ['label' => (string) $item->name, 'amount' => (float) $item->quantity * (float) $item->price])->all(),
            ]);

        $realisasi = RealisasiItem::with('realizasi.advance.user', 'realizasi.advance.project.deal')
            ->whereHas('realizasi.advance', fn ($query) => $query->where('status', '!=', Advance::STATUS_DITOLAK))
            ->where(fn ($query) => $range->apply($query, 'receipt_date')
                ->orWhere(fn ($query) => $query->whereNull('receipt_date')->whereHas('realizasi', fn ($batch) => $range->apply($batch, 'created_at'))))
            ->get()
            ->map(function (RealisasiItem $item) {
                $advance = $item->realizasi->advance;

                return [
                    'id'       => $item->id,
                    'type'     => 'advance',
                    'date'     => ($item->receipt_date ?? $item->realizasi->created_at)?->toDateString(),
                    'amount'   => (float) $item->subtotal,
                    'category' => $advance->category ?: 'Tanpa kategori',
                    'project'  => \App\Helpers\ClientLabel::project($advance->project),
                    'person'   => $advance->user?->fullName ?? 'Tanpa nama',
                    'items'    => [['label' => (string) $item->name, 'amount' => (float) $item->subtotal]],
                ];
            });

        return $expenses->concat($realisasi)->values();
    }
}
