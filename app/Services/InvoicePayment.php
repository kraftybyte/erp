<?php

namespace App\Services;

use App\Exceptions\InvoicePaymentException;
use App\Models\BankMutation;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mencatat pembayaran invoice penjualan. Satu-satunya jalur, dipakai tombol
 * Bayar di ERP maupun bot laporan keuangan di Telegram.
 */
class InvoicePayment
{
    /**
     * Invoice yang masih bisa dibayar: penjualan, belum lunas, tidak dibatalkan.
     */
    public static function isPayable(Invoice $invoice): bool
    {
        return $invoice->type === 'sale'
            && self::remaining($invoice) > 0
            && ! in_array($invoice->status, ['paid', 'cancelled'], true);
    }

    /**
     * Sisa tagihan. Untuk invoice DP dihitung dari uang mukanya, bukan harga penuh.
     */
    public static function remaining(Invoice $invoice): float
    {
        return max(round($invoice->amountDue() - (float) $invoice->paid, 2), 0);
    }

    /**
     * Catat $amount yang diterima di rekening $account.
     *
     * Baris invoice dikunci selama pencatatan: tanpa itu dua pembayaran yang
     * dicatat bersamaan (mis. dari ERP dan Telegram) bisa melebihi tagihan.
     *
     * @param  ?Carbon  $receivedAt  tanggal uang masuk (dari mutasi rekening); default hari ini
     * @param  ?string  $source      asal pencatatan untuk keterangan transaksi, mis. "mutasi rekening"
     *
     * @throws InvoicePaymentException
     */
    public function pay(Invoice $invoice, float $amount, PaymentAccount $account, User $by, ?Carbon $receivedAt = null, ?string $source = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $amount, $account, $by, $receivedAt, $source) {
            $invoice = Invoice::lockForUpdate()->find($invoice->getKey());

            if (! $invoice || ! self::isPayable($invoice)) {
                throw new InvoicePaymentException('Invoice ini sudah lunas, dibatalkan, atau bukan invoice penjualan.');
            }

            $amount    = round($amount, 2);
            $remaining = self::remaining($invoice);

            if ($amount <= 0) {
                throw new InvoicePaymentException('Nominal pembayaran harus lebih dari nol.');
            }

            if ($amount > $remaining) {
                throw new InvoicePaymentException('Jumlah pembayaran melebihi sisa tagihan (Rp ' . number_format($remaining, 0, ',', '.') . ').');
            }

            $due     = $invoice->amountDue();
            $newPaid = round((float) $invoice->paid + $amount, 2);
            $status  = $newPaid >= round($due, 2) ? 'paid' : 'partial';
            $dp      = $invoice->dpPercentage();

            $invoice->update([
                'paid'   => $newPaid,
                'status' => $status,
                // Keterangan yang terbaca manusia; PDF pelunasan membaca parent_invoice_id, bukan teks ini.
                'notes'  => $dp !== null && $status === 'paid'
                    ? "DP: {$dp}% - Rp " . number_format($newPaid, 0, ',', '.') . "\n"
                    : $invoice->notes,
            ]);

            $invoice->invoiceMetas()->create(['key' => 'payments', 'value' => $amount]);

            Transaction::create([
                'payment_account_id' => $account->id,
                'created_by'         => $by->id,
                'type'               => 'in',
                'category'           => 'invoice',
                'amount'             => $amount,
                'reference_type'     => 'invoice',
                'reference_id'       => $invoice->id,
                'transaction_date'   => $receivedAt ?? now(),
                'description'        => 'Pembayaran Invoice ' . $invoice->uuid . ' dari ' . ($invoice->nama_perusahaan ?? '-') . ($source ? " ({$source})" : ''),
            ]);

            // Uang masuk: saldo dihitung ulang dari mutasi (initial + in - out).
            $account->syncBalanceFromTransactions();

            $invoice->invoiceLogs()->create([
                'log'  => 'Paid ' . number_format($amount, 2) . ' ' . ($invoice->currency?->iso ?? 'id') . " from {$account->name} By: {$by->name}" . ($source ? " ({$source})" : ''),
                'type' => 'payment',
            ]);

            return $invoice;
        });
    }

    /**
     * Potongan pajak oleh klien (PPh 23): tagihan berkurang tanpa uang masuk,
     * jadi tanpa transaksi rekening. Dicatat di metadata dan log invoice;
     * bukti potongnya menyusul dari klien.
     *
     * @throws InvoicePaymentException
     */
    public function withhold(Invoice $invoice, float $amount, User $by, string $tax = 'PPh 23'): Invoice
    {
        return DB::transaction(function () use ($invoice, $amount, $by, $tax) {
            $invoice = Invoice::lockForUpdate()->find($invoice->getKey());

            if (! $invoice || ! self::isPayable($invoice)) {
                throw new InvoicePaymentException('Invoice ini sudah lunas, dibatalkan, atau bukan invoice penjualan.');
            }

            $amount = round($amount, 2);

            if ($amount <= 0 || $amount > self::remaining($invoice)) {
                throw new InvoicePaymentException("Potongan {$tax} tidak boleh melebihi sisa tagihan.");
            }

            $newPaid = round((float) $invoice->paid + $amount, 2);

            $invoice->update([
                'paid'   => $newPaid,
                'status' => $newPaid >= round($invoice->amountDue(), 2) ? 'paid' : 'partial',
            ]);

            $invoice->invoiceMetas()->create(['key' => 'withholding', 'value' => $amount]);
            $invoice->invoiceLogs()->create([
                'log'  => "Potongan {$tax} " . number_format($amount, 2) . " oleh klien (bukti potong menyusul) By: {$by->name}",
                'type' => 'payment',
            ]);

            return $invoice;
        });
    }

    /**
     * Pembayaran dan potongan pajak yang bisa dibatalkan, untuk pilihan di ERP:
     * ['payment:ID' | 'withholding:ID' => keterangan].
     *
     * @return array<string, string>
     */
    public static function cancellable(Invoice $invoice): array
    {
        $payments = Transaction::with('paymentAccount')
            ->where('reference_type', Transaction::REFERENCE_INVOICE)
            ->where('reference_id', $invoice->id)
            ->where('type', Transaction::TYPE_IN)
            ->orderBy('transaction_date')->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Transaction $t) => ['payment:' . $t->id => $t->transaction_date?->translatedFormat('j M Y')
                . ' · Rp ' . number_format((float) $t->amount, 0, ',', '.') . ' · ' . ($t->paymentAccount?->name ?? 'rekening terhapus')
                . (str_contains((string) $t->description, '(' . \App\Services\BankStatement\MutationRecorder::SOURCE . ')') ? ' (dari mutasi)' : '')]);

        $withholdings = $invoice->invoiceMetas()->where('key', 'withholding')->orderBy('id')->get()
            ->mapWithKeys(fn ($meta) => ['withholding:' . $meta->id => $meta->created_at?->translatedFormat('j M Y')
                . ' · Potongan pajak klien Rp ' . number_format((float) $meta->value, 0, ',', '.')]);

        return $payments->union($withholdings)->all();
    }

    /**
     * Riwayat pembayaran untuk halaman invoice: uang masuk dan potongan pajak
     * urut tanggal, dengan total dibayar dan sisa tagihan setelah tiap baris.
     * Invoice lama yang "paid"-nya lebih besar dari catatannya mendapat baris
     * pembuka "tanpa transaksi rekening", supaya totalnya tetap sama dengan
     * yang tercatat. Pembatalan diambil dari log invoice.
     *
     * @return array{rows: array<int, array<string, mixed>>, cancelled: array<int, array{date: ?Carbon, log: string}>, due: float, paid: float, remaining: float}
     */
    public static function history(Invoice $invoice): array
    {
        $rows = $invoice->payments()->with(['paymentAccount', 'user'])->get()
            ->map(fn (Transaction $t) => [
                'date'   => $t->transaction_date,
                'what'   => 'Uang masuk',
                'detail' => collect([
                    $t->paymentAccount?->name ?? 'rekening terhapus',
                    $t->user?->name ? 'dicatat ' . $t->user->name : null,
                    str_contains((string) $t->description, '(' . BankStatement\MutationRecorder::SOURCE . ')') ? 'dari mutasi rekening' : null,
                    str_contains((string) $t->description, '(' . Telegram\InvoicePaymentFlow::SOURCE . ')') ? 'lewat bot Telegram' : null,
                ])->filter()->implode(' · '),
                'amount' => (float) $t->amount,
                'sort'   => $t->transaction_date?->format('Y-m-d') . '|0|' . str_pad((string) $t->id, 10, '0', STR_PAD_LEFT),
            ])
            ->concat($invoice->invoiceMetas()->where('key', 'withholding')->get()->map(fn ($meta) => [
                'date'   => $meta->created_at,
                'what'   => 'Potongan pajak klien',
                'detail' => 'tanpa uang masuk, bukti potong dari klien',
                'amount' => (float) $meta->value,
                'sort'   => $meta->created_at?->format('Y-m-d') . '|1|' . str_pad((string) $meta->id, 10, '0', STR_PAD_LEFT),
            ]))
            ->sortBy('sort')
            ->values();

        $paid      = round((float) $invoice->paid, 2);
        $untracked = round($paid - $rows->sum('amount'), 2);

        if ($untracked > 0.01) {
            $rows->prepend([
                'date'   => null,
                'what'   => 'Tercatat dibayar tanpa transaksi rekening',
                'detail' => 'pembayaran lama sebelum dicatat per transaksi',
                'amount' => $untracked,
            ]);
        }

        $due     = round($invoice->amountDue(), 2);
        $running = 0.0;
        $rows    = $rows->map(function (array $row) use (&$running, $due) {
            $running += $row['amount'];

            return $row + ['paid_after' => round($running, 2), 'remaining_after' => max(round($due - $running, 2), 0)];
        })->all();

        $cancelled = $invoice->invoiceLogs()->where('type', 'payment')->where('log', 'like', '%dibatalkan By:%')->orderBy('id')->get()
            ->map(fn ($log) => ['date' => $log->created_at, 'log' => (string) $log->log])->all();

        return ['rows' => $rows, 'cancelled' => $cancelled, 'due' => $due, 'paid' => $paid, 'remaining' => self::remaining($invoice)];
    }

    /**
     * Batalkan pembayaran yang salah catat: transaksi rekeningnya dihapus
     * (saldo dihitung ulang) dan tagihan terbuka lagi sebesar nominal itu.
     * Bila dicatat lewat /mutasi, baris mutasinya dilepas supaya bisa
     * dicocokkan ulang, bersama potongan PPh yang ikut dicatat dengannya.
     *
     * @throws InvoicePaymentException
     */
    public function cancel(Invoice $invoice, int $transactionId, User $by, string $reason): Invoice
    {
        return DB::transaction(function () use ($invoice, $transactionId, $by, $reason) {
            $invoice = Invoice::lockForUpdate()->find($invoice->getKey());
            $payment = $invoice ? Transaction::lockForUpdate()
                ->whereKey($transactionId)
                ->where('reference_type', Transaction::REFERENCE_INVOICE)
                ->where('reference_id', $invoice->id)
                ->where('type', Transaction::TYPE_IN)
                ->first() : null;

            if (! $payment) {
                throw new InvoicePaymentException('Pembayaran ini tidak ada di invoice tersebut (mungkin sudah dibatalkan).');
            }

            $amount   = round((float) $payment->amount, 2);
            $account  = $payment->paymentAccount;
            $withheld = $this->releaseMutation($payment);

            $payment->delete();
            $account?->syncBalanceFromTransactions();
            $this->forgetMeta($invoice, 'payments', $amount);

            // Potongan dari mutasi yang sama ikut dibatalkan, kecuali sudah dibatalkan sendiri.
            $withheld = $withheld > 0 && $this->forgetMeta($invoice, 'withholding', $withheld) ? $withheld : 0;

            return $this->reopen($invoice, $amount + $withheld, 'Pembayaran Rp ' . number_format($amount, 0, ',', '.')
                . ' (' . ($account?->name ?? 'rekening terhapus') . ', ' . $payment->transaction_date?->format('d/m/Y') . ')'
                . ($withheld > 0 ? ' dan potongan pajak Rp ' . number_format($withheld, 0, ',', '.') : ''), $by, $reason);
        });
    }

    /**
     * Batalkan potongan pajak klien yang salah catat; tagihan terbuka lagi sebesar potongan itu.
     *
     * @throws InvoicePaymentException
     */
    public function cancelWithholding(Invoice $invoice, int $metaId, User $by, string $reason): Invoice
    {
        return DB::transaction(function () use ($invoice, $metaId, $by, $reason) {
            $invoice = Invoice::lockForUpdate()->find($invoice->getKey());
            $meta    = $invoice?->invoiceMetas()->where('key', 'withholding')->whereKey($metaId)->first();

            if (! $meta) {
                throw new InvoicePaymentException('Potongan pajak ini tidak ada di invoice tersebut (mungkin sudah dibatalkan).');
            }

            $amount = round((float) $meta->value, 2);
            $meta->delete();

            return $this->reopen($invoice, $amount, 'Potongan pajak Rp ' . number_format($amount, 0, ',', '.'), $by, $reason);
        });
    }

    /** Kurangi yang sudah dibayar, hitung ulang statusnya, dan catat siapa serta alasannya. */
    private function reopen(Invoice $invoice, float $amount, string $what, User $by, string $reason): Invoice
    {
        $paid = max(round((float) $invoice->paid - $amount, 2), 0);

        $invoice->update([
            'paid'   => $paid,
            // Invoice yang dibatalkan tetap dibatalkan; selain itu kembali menunggu pembayaran.
            'status' => match (true) {
                $invoice->status === 'cancelled'         => 'cancelled',
                $paid >= round($invoice->amountDue(), 2) => 'paid',
                $paid > 0                                => 'partial',
                default                                  => 'pending',
            },
        ]);

        $invoice->invoiceLogs()->create([
            'log'  => "{$what} dibatalkan By: {$by->name}. Alasan: {$reason}",
            'type' => 'payment',
        ]);

        return $invoice;
    }

    /** Hapus satu catatan meta bernominal sama; false bila tidak ada. */
    private function forgetMeta(Invoice $invoice, string $key, float $amount): bool
    {
        $meta = $invoice->invoiceMetas()->where('key', $key)->orderByDesc('id')->get()
            ->first(fn ($meta) => round((float) $meta->value, 2) === $amount);

        return (bool) $meta?->delete();
    }

    /**
     * Lepas pembayaran dari baris /mutasi-nya. Baris yang tidak lagi membayar
     * apa pun dihapus, jadi bisa dicocokkan dan dicatat ulang dari /mutasi.
     *
     * @return float potongan pajak yang dicatat bersama pembayaran ini
     */
    private function releaseMutation(Transaction $payment): float
    {
        $matches  = fn (array $target) => (int) ($target['transaction_id'] ?? 0) === $payment->id;
        $mutation = BankMutation::holding($payment, lock: true);

        if (! $mutation) {
            return 0;
        }

        [$released, $kept] = collect($mutation->targets)->partition($matches);
        $kept->isEmpty() ? $mutation->delete() : $mutation->update(['targets' => $kept->values()->all()]);

        return round((float) ($released->first()['withholding'] ?? 0), 2);
    }
}
