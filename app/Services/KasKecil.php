<?php

namespace App\Services;

use App\Models\PaymentAccount;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kas Kecil: rekening jenis kas_kecil, satu per pemegang petty cash.
 *
 * Transfer petty cash dari rekening bank dicatat sebagai pindah uang: keluar
 * dari bank (kategori petty_cash) dan masuk ke Kas Kecil (reference
 * transfer → transaksi keluar asalnya). Pindah uang bukan pemasukan maupun
 * pengeluaran; yang dihitung pengeluaran adalah nota yang dibayar dari Kas Kecil.
 */
class KasKecil
{
    /**
     * Kas Kecil aktif, yang namanya tertulis di berita transfer lebih dulu.
     *
     * @return Collection<int, array{account: PaymentAccount, named: bool}>
     */
    public static function forTransfer(string $description): Collection
    {
        $text = mb_strtoupper($description);

        return PaymentAccount::active()->kasKecil()->orderBy('name')->get()
            ->map(fn (PaymentAccount $box) => ['account' => $box, 'named' => self::names($box, $text)])
            ->sortByDesc('named')
            ->values();
    }

    /**
     * Catat masuknya transfer petty cash $out (keluar dari rekening bank) ke Kas Kecil $box.
     */
    public static function receive(PaymentAccount $box, Transaction $out, ?User $by = null): Transaction
    {
        $in = Transaction::create([
            'payment_account_id' => $box->id,
            'created_by'         => $by?->id ?? $out->created_by,
            'type'               => Transaction::TYPE_IN,
            'category'           => 'petty_cash',
            'amount'             => $out->amount,
            'reference_type'     => Transaction::REFERENCE_TRANSFER,
            'reference_id'       => $out->id,
            'transaction_date'   => $out->transaction_date,
            'description'        => 'Petty cash dari ' . ($out->paymentAccount?->name ?? 'rekening') . ': ' . $out->description,
        ]);

        $box->syncBalanceFromTransactions();

        return $in;
    }

    /**
     * Petty cash keluar dari rekening bank yang belum masuk Kas Kecil mana pun
     * (dicatat sebelum Kas Kecil dibuat).
     */
    public static function unclaimed(): Builder
    {
        return Transaction::query()
            ->where('type', Transaction::TYPE_OUT)
            ->where('category', 'petty_cash')
            ->whereNotIn('payment_account_id', PaymentAccount::kasKecil()->select('id'))
            ->whereNotIn('id', self::transferSources());
    }

    /**
     * Masukkan petty cash lama ($ids, dari unclaimed()) ke Kas Kecil $box.
     * Hanya saat Finance menekan tombolnya; transaksi bank-nya tidak diubah.
     *
     * @param  array<int, int>  $ids
     */
    public static function claim(PaymentAccount $box, array $ids, User $by): int
    {
        return DB::transaction(function () use ($box, $ids, $by) {
            $outs = self::unclaimed()->whereKey($ids)->lockForUpdate()->get();

            $outs->each(fn (Transaction $out) => self::receive($box, $out, $by));

            return $outs->count();
        });
    }

    /** Id transaksi keluar yang sudah dipindah ke Kas Kecil. */
    public static function transferSources(): \Illuminate\Database\Query\Builder
    {
        return DB::table('transactions')
            ->where('reference_type', Transaction::REFERENCE_TRANSFER)
            ->whereNotNull('reference_id')
            ->select('reference_id');
    }

    /** Nama pemegang (kata 3 huruf ke atas) tertulis di berita transfer. */
    private static function names(PaymentAccount $box, string $text): bool
    {
        $words = array_filter(preg_split('/[^\p{L}]+/u', mb_strtoupper((string) $box->account_holder)) ?: [], fn (string $word) => mb_strlen($word) >= 3);

        return $words !== [] && collect($words)->contains(fn (string $word) => preg_match('/\b' . preg_quote($word, '/') . '\b/u', $text));
    }
}
