<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kas Kecil yang dipotong oleh nota (batch realisasi atau expense), dan jam di
 * struk/transaksi bila ada. Semua boleh kosong: data lama tidak berubah.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'realisasi_batches' => ['kas_kecil_id' => 'box'],
        'realisasi_items'   => ['receipt_time' => 'time'],
        'expenses'          => ['kas_kecil_id' => 'box', 'receipt_time' => 'time'],
        'transactions'      => ['transaction_time' => 'time'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $kind) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $kind === 'time'
                        ? $blueprint->time($column)->nullable()
                        : $blueprint->unsignedBigInteger($column)->nullable()->index());
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn(array_keys($columns)));
        }
    }
};
