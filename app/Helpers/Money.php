<?php

namespace App\Helpers;

class Money
{
    /**
     * Nilai awal untuk input angka (->numeric(), type=number): tanpa pemisah
     * ribuan dan tanpa nol desimal di belakang, mis. "780490.9" atau "5000000".
     *
     * Jangan tampilkan "780.491" di input angka: browser dan validator
     * membacanya sebagai 780,491, sehingga nominal tersimpan seperseribu.
     */
    public static function inputValue(mixed $amount): ?string
    {
        if ($amount === null || $amount === '') {
            return null;
        }

        return rtrim(rtrim(number_format((float) $amount, 2, '.', ''), '0'), '.');
    }

    /** "Rp 1.250.000"; tanda minus dibuang, labelnya yang menjelaskan arah. */
    public static function rupiah(mixed $amount): string
    {
        return 'Rp ' . number_format(abs((float) $amount), 0, ',', '.');
    }

    /** Ringkas untuk dibaca sekilas: "Rp 950 rb", "Rp 12,4 jt", "Rp 1,2 M". */
    public static function short(mixed $amount): string
    {
        $value = abs((float) $amount);
        $one   = fn (float $n) => str_replace(',0', '', number_format($n, 1, ',', '.'));

        return match (true) {
            $value >= 999_950_000 => 'Rp ' . $one($value / 1e9) . ' M',
            $value >= 999_500     => 'Rp ' . $one($value / 1e6) . ' jt',
            $value >= 1_000       => 'Rp ' . number_format($value / 1e3, 0, ',', '.') . ' rb',
            default               => self::rupiah($value),
        };
    }

    /** Dengan tanda: "Rp 1.250.000" atau "-Rp 1.250.000" (saldo, transaksi keluar). */
    public static function signed(mixed $amount): string
    {
        return ((float) $amount < 0 ? '-' : '') . self::rupiah($amount);
    }

    /**
     * Nominal invoice dalam mata uangnya: Rupiah tanpa ",00", mata uang lain
     * dengan kode dan dua desimal, format Indonesia ("USD 1.250,50").
     */
    public static function inCurrency(mixed $amount, ?string $iso): string
    {
        $iso = strtoupper((string) $iso) ?: 'IDR';

        return $iso === 'IDR'
            ? self::signed($amount)
            : $iso . ' ' . number_format((float) $amount, 2, ',', '.');
    }

    /** Jumlah barang: 2.00 → "2", 1.50 → "1,5". */
    public static function qty(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',');
    }
}
