<?php

namespace App\Services\BankStatement;

use App\Enums\FinanceCategory;
use App\Exceptions\InvoicePaymentException;
use App\Exceptions\PaymentDateException;
use App\Exceptions\PayoutException;
use App\Models\Advance;
use App\Models\BankMutation;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\RealisasiItem;
use App\Models\Transaction;
use App\Models\UnprovenPayment;
use App\Models\User;
use App\Services\InvoicePayment;
use App\Services\KasKecil;
use App\Services\PaymentDate;
use App\Services\Payout;
use App\Services\ProformaConversion;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mencatat mutasi yang sudah dipastikan Finance: pembayaran invoice lewat
 * InvoicePayment, expense/advance lewat Payout (jalur yang sama dengan ERP),
 * dengan tanggal transaksi = tanggal mutasi. Gaji/lembur/fee freelance
 * menjadi expense baru yang langsung dibayar; petty cash menjadi uang keluar
 * rekening, atau pindah ke Kas Kecil pemegangnya bila ada; nota advance dikaitkan (dan pembayarannya pindah dari Kas Kecil ke rekening ini, lihat linkNota). Pembayaran yang sudah dicatat
 * manual di ERP tidak dicatat lagi, tetapi dikaitkan ke mutasinya dan
 * tanggalnya disamakan dengan tanggal bank.
 *
 * Setiap mutasi dicatat dalam satu transaksi database bersama baris
 * bank_mutations-nya; sidik jari mutasi unik per rekening, jadi tombol yang
 * ditekan dua kali atau unggahan ulang tidak mencatat dua kali. Satu mutasi
 * yang gagal (mis. invoice baru saja dilunasi dari ERP) tidak membatalkan
 * yang lain.
 */
class MutationRecorder
{
    public const SOURCE = 'mutasi rekening';

    public function __construct(private InvoicePayment $payments, private Payout $payout, private ProformaConversion $proformas, private PaymentDate $dates) {}

    /**
     * @param  array<int, array{row: array, targets: array<int, array{type: string, id: int, amount: float}>}>  $items
     * @return array{recorded: array<int, array{row: array, targets: array}>, failed: array<int, array{row: array, reason: string}>}
     */
    public function record(PaymentAccount $account, User $by, array $items, string $upload): array
    {
        $recorded = [];
        $failed   = [];

        foreach ($items as $item) {
            try {
                $recorded[] = DB::transaction(fn () => $this->recordOne($account, $by, $item, $upload));
            } catch (UniqueConstraintViolationException) {
                $failed[] = ['row' => $item['row'], 'reason' => 'Mutasi ini sudah pernah dicatat.'];
            } catch (InvoicePaymentException|PayoutException|PaymentDateException $e) {
                $failed[] = ['row' => $item['row'], 'reason' => $e->getMessage()];
            } catch (ModelNotFoundException) {
                $failed[] = ['row' => $item['row'], 'reason' => 'Invoice/pengajuannya tidak ditemukan (mungkin baru dihapus).'];
            }
        }

        return ['recorded' => $recorded, 'failed' => $failed];
    }

    private function recordOne(PaymentAccount $account, User $by, array $item, string $upload): array
    {
        $row = $item['row'];

        // Dibuat dulu: sidik jari yang sudah ada langsung menghentikan mutasi ini.
        $mutation = BankMutation::create([
            'payment_account_id' => $account->id,
            'fingerprint'        => $row['key'],
            'mutation_date'      => $row['date'],
            'direction'          => $row['direction'],
            'amount'             => $row['amount'],
            'description'        => Str::limit($row['description'], 1000, ''),
            'balance'            => $row['balance'] ?? null,
            'targets'            => [],
            'upload'             => $upload,
            'recorded_by'        => $by->id,
        ]);

        UnprovenPayment::where('payment_account_id', $account->id)->where('fingerprint', $row['key'])->delete();

        $date      = Carbon::parse($row['date']);
        $reference = Str::limit('Mutasi ' . $date->format('d/m/Y') . ': ' . $row['description'], 250, '');
        $targets   = [];

        foreach ($item['targets'] as $target) {
            if ($target['type'] === 'link') {
                $targets[] = $this->link($account, (int) $target['transaction_id'], $date);

                continue;
            }

            // Petty cash saat nota memotong rekening bank langsung: hanya ditandai.
            if ($target['type'] === 'petty_cash' && ! empty($target['no_transaction'])) {
                $targets[] = $target;

                continue;
            }

            if (in_array($target['type'], ['bank_fee', 'bank_interest', 'petty_cash'], true)) {
                $targets[] = $target + ['transaction_id' => $this->bankCharge($account, $by, $mutation, $target, $row, $date)];

                continue;
            }

            if ($target['type'] === 'nota') {
                $targets[] = $this->linkNota($account, $target);

                continue;
            }

            if ($target['type'] === 'new_expense') {
                $targets[] = $this->newExpense($account, $by, $target, $date, $reference);

                continue;
            }

            // Proforma yang dibayar klien: dijadikan invoice #SC dulu, lalu dicatat.
            if ($target['type'] === 'invoice' && Invoice::whereKey($target['id'])->value('type') === 'estimate') {
                $target['converted_from'] = Invoice::whereKey($target['id'])->value('uuid');
                $this->proformas->toInvoice(Invoice::findOrFail($target['id']));
            }

            match ($target['type']) {
                'invoice' => $this->payments->pay(Invoice::findOrFail($target['id']), (float) $target['amount'], $account, $by, $date, self::SOURCE),
                'expense' => ! empty($target['from_kas_kecil'])
                    ? KasKecil::expenseFromBank(Expense::findOrFail($target['id']), $account, $reference)
                    : $this->payout->expense(Expense::findOrFail($target['id']), (float) $target['amount'], $account, $by, ['reference' => $reference], $date),
                'advance' => $this->payout->advance(Advance::findOrFail($target['id']), (float) $target['amount'], $account, $by, ['reference_number' => $reference], $date),
            };

            $transaction = Transaction::where('payment_account_id', $account->id)
                ->where('reference_type', $target['type'])
                ->where('reference_id', $target['id'])
                ->latest('id')
                ->value('id');

            // Klien memotong PPh 23: sisanya lunas tanpa uang masuk.
            if ($target['type'] === 'invoice' && ($target['withholding'] ?? 0) > 0) {
                $this->payments->withhold(Invoice::findOrFail($target['id']), (float) $target['withholding'], $by, $target['withholding_label'] ?? 'PPh 23');
            }

            $targets[] = $target + ['transaction_id' => $transaction];
        }

        $mutation->update(['targets' => $targets]);

        return ['row' => $row, 'targets' => $targets];
    }

    /**
     * Pembayaran yang sudah dicatat manual: tanggalnya disamakan dengan
     * mutasi dan transaksinya dicatat sebagai milik mutasi ini (seperti yang
     * dicatat dari /mutasi), jadi tanggalnya tidak bisa diubah lagi dari ERP.
     */
    private function link(PaymentAccount $account, int $transactionId, Carbon $date): array
    {
        $payment = Transaction::where('payment_account_id', $account->id)->lockForUpdate()->findOrFail($transactionId);

        if (BankMutation::holding($payment)) {
            throw new PaymentDateException('Pembayaran yang sudah tercatat ini sudah dikaitkan ke mutasi lain.');
        }

        // Nota tetap pada tanggal struknya, bukan tanggal bank.
        if ($payment->reference_type !== Transaction::REFERENCE_NOTA) {
            $this->dates->move($payment, $date);
        }

        // Sudah terbukti di bank: tidak lagi mengikuti perubahan expense-nya.
        if ($payment->reference_type === Transaction::REFERENCE_EXPENSE) {
            Expense::whereKey($payment->reference_id)->where('kas_kecil_id', $account->id)->update(['kas_kecil_id' => null]);
        }

        return [
            'type'           => $payment->reference_type ?? Transaction::REFERENCE_MANUAL,
            'id'             => $payment->reference_id,
            'amount'         => (float) $payment->amount,
            'transaction_id' => $payment->id,
            'linked'         => true,
        ];
    }

    /**
     * Transfer vendor yang notanya sudah ada di advance. Advance dibayar di
     * depan: dikaitkan saja, karena uangnya sudah dicatat saat dicairkan.
     * Advance plafon: potongannya pindah dari Kas Kecil ke rekening ini,
     * tanggalnya tetap tanggal nota. Satu nota satu transfer.
     */
    private function linkNota(PaymentAccount $account, array $target): array
    {
        $item = RealisasiItem::with('realizasi.advance')->findOrFail((int) $target['id']);

        if (isset(MutationMatcher::linkedNotaIds()[$item->id])) {
            throw new PayoutException('Nota ini sudah dikaitkan ke mutasi lain.');
        }

        // Kelebihan advance yang dibayar di depan juga punya potongan sendiri.
        $transaction = KasKecil::tracks($item) || KasKecil::cuts([$item->id]) ? KasKecil::notaFromBank($item, $account) : null;

        return array_filter(['transaction_id' => $transaction]) + ['type' => 'nota', 'id' => $item->id, 'advance_id' => $item->realizasi?->advance_id, 'amount' => (float) $target['amount'], 'what' => (string) ($target['what'] ?? "Nota #{$item->id}")];
    }

    /**
     * Gaji, lembur, atau fee freelance: expense baru atas nama yang mencatat,
     * langsung dibayar dari rekening ini. Tanpa notifikasi pengajuan dan
     * tombol Setujui/Tolak: ini pembukuan transfer yang sudah terjadi. Dipakai juga
     * untuk struk yang diunggah di Pembayaran tanpa bukti (UnprovenReceipt), yang
     * membawa file dan tanggal struknya.
     */
    private function newExpense(PaymentAccount $account, User $by, array $target, Carbon $date, string $reference): array
    {
        if (! FinanceCategory::tryFrom((string) ($target['category'] ?? '')) || (float) $target['amount'] <= 0) {
            throw new PayoutException('Kategori expense dari mutasi tidak dikenal.');
        }

        $expense = Expense::withoutEvents(function () use ($account, $by, $target, $date, $reference) {
            $expense = Expense::create([
                'user_id'            => $by->id,
                'submission_date'    => $target['receipt_date'] ?? $date->toDateString(),
                'attachment'         => $target['attachment'] ?? null,
                'category'           => $target['category'],
                'keterangan_expense' => Str::limit((string) $target['description'], 250, ''),
                'amount'             => (float) $target['amount'],
                'status'             => 'Disetujui',
                'approved_by'        => $by->id,
            ]);

            return $this->payout->expense($expense, (float) $target['amount'], $account, $by, ['reference' => $reference], $date);
        });

        return [
            'type'           => 'new_expense',
            'id'             => $expense->id,
            'category'       => $expense->category,
            'amount'         => (float) $target['amount'],
            'what'           => (string) ($target['what'] ?? "Expense #{$expense->id}"),
            'transaction_id' => Transaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->latest('id')->value('id'),
        ];
    }

    /**
     * Biaya admin/pajak (keluar) atau bunga (masuk) bank, atau petty cash
     * (keluar), sebagai transaksi rekening supaya saldo ERP sama dengan bank.
     */
    private function bankCharge(PaymentAccount $account, User $by, BankMutation $mutation, array $target, array $row, Carbon $date): int
    {
        $interest    = $target['type'] === 'bank_interest';
        $transaction = Transaction::create([
            'payment_account_id' => $account->id,
            'created_by'         => $by->id,
            'type'               => $interest ? 'in' : 'out',
            'category'           => $target['type'],
            'amount'             => (float) $target['amount'],
            'reference_type'     => 'bank_mutation',
            'reference_id'       => $mutation->id,
            'transaction_date'   => $date->toDateString(),
            'description'        => match ($target['type']) {
                'bank_interest' => 'Bunga bank: ',
                'petty_cash'    => 'Petty cash: ',
                default         => 'Biaya bank: ',
            } . Str::limit($row['description'], 200, ''),
        ]);

        $account->syncBalanceFromTransactions();

        // Petty cash ke Kas Kecil pemegangnya: uangnya pindah, bukan keluar.
        if ($target['type'] === 'petty_cash' && ($box = PaymentAccount::kasKecil()->find($target['kas_kecil_id'] ?? null))) {
            KasKecil::receive($box, $transaction, $by);
        }

        return $transaction->id;
    }
}
