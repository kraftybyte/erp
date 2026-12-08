<?php

namespace App\Services;

use App\Exceptions\PaymentDateException;
use App\Models\Advance;
use App\Models\BankMutation;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payslip;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tanggal bayar invoice, expense, dan advance = tanggal transaksi rekening
 * pembayarannya (tanggal di bukti bayar atau mutasi), bukan kapan tombol
 * Bayar ditekan. Yang sudah tercatat bisa dikoreksi tanpa dibatalkan;
 * pembayaran dari mutasi rekening mengikuti tanggal bank.
 */
class PaymentDate
{
    /** Transaksi rekening pembayaran $record: uang masuk invoice, uang keluar expense/advance. */
    public static function payments(Invoice|Expense|Advance $record): Builder
    {
        return Transaction::query()
            ->where('reference_type', match (true) {
                $record instanceof Invoice => Transaction::REFERENCE_INVOICE,
                $record instanceof Expense => Transaction::REFERENCE_EXPENSE,
                default                    => Transaction::REFERENCE_ADVANCE,
            })
            ->where('reference_id', $record->getKey())
            ->where('type', $record instanceof Invoice ? Transaction::TYPE_IN : Transaction::TYPE_OUT);
    }

    /**
     * Pembayaran yang tanggalnya bisa diubah, untuk pilihan di ERP: [id transaksi => keterangan].
     *
     * @return array<int, string>
     */
    public static function options(Invoice|Expense|Advance $record): array
    {
        return self::payments($record)->with('paymentAccount')->orderBy('transaction_date')->orderBy('id')->get()
            ->reject(fn (Transaction $payment) => BankMutation::holding($payment) !== null)
            ->mapWithKeys(fn (Transaction $payment) => [$payment->id => $payment->transaction_date?->locale('id')->translatedFormat('j M Y')
                . ' · Rp ' . number_format((float) $payment->amount, 0, ',', '.') . ' · ' . ($payment->paymentAccount?->name ?? 'rekening terhapus')])
            ->all();
    }

    /**
     * @throws PaymentDateException
     */
    public function change(Invoice|Expense|Advance $record, int $transactionId, Carbon $date, User $by): Transaction
    {
        if ($date->copy()->startOfDay()->isAfter(today())) {
            throw new PaymentDateException('Tanggal bayar tidak boleh setelah hari ini.');
        }

        return DB::transaction(function () use ($record, $transactionId, $date, $by) {
            $payment = self::payments($record)->whereKey($transactionId)->lockForUpdate()->first()
                ?? throw new PaymentDateException('Pembayaran ini tidak ada (mungkin sudah dibatalkan).');

            if (BankMutation::holding($payment)) {
                throw new PaymentDateException('Pembayaran ini dicatat dari mutasi rekening, jadi tanggalnya mengikuti tanggal bank.');
            }

            $old = $payment->transaction_date;
            $this->move($payment, $date);

            if ($record instanceof Invoice) {
                $record->invoiceLogs()->create([
                    'log'  => 'Tanggal bayar Rp ' . number_format((float) $payment->amount, 0, ',', '.') . ' diubah dari '
                        . $old?->format('d/m/Y') . ' ke ' . $date->format('d/m/Y') . " By: {$by->name}",
                    'type' => 'payment',
                ]);
            }

            return $payment;
        });
    }

    /** Pindahkan tanggal transaksi; tanggal yang disalin darinya ikut disamakan. */
    public function move(Transaction $payment, Carbon $date): void
    {
        $payment->update(['transaction_date' => $date->toDateString()]);

        match ($payment->reference_type) {
            // paid_at advance = pembayaran pertama (bayar paralel bisa beberapa kali).
            Transaction::REFERENCE_ADVANCE => Advance::whereKey($payment->reference_id)->update(['paid_at' => Transaction::where('reference_type', Transaction::REFERENCE_ADVANCE)
                ->where('reference_id', $payment->reference_id)->where('type', Transaction::TYPE_OUT)->min('transaction_date')]),
            'payslip' => Payslip::whereKey($payment->reference_id)->update(['paid_at' => $date->toDateString()]),
            default   => null,
        };
    }
}
