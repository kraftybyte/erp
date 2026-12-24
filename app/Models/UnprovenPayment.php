<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uang keluar di mutasi rekening yang belum ada pasangannya di ERP. Dihapus
 * saat mutasinya dicatat (MutationRecorder); yang memang tanpa bukti
 * (mis. pindah ke rekening sendiri) ditandai beres dengan catatan.
 */
class UnprovenPayment extends Model
{
    protected $fillable = [
        'payment_account_id',
        'fingerprint',
        'mutation_date',
        'amount',
        'description',
        'note',
        'resolved_at',
        'resolved_by',
        'resolved_note',
    ];

    protected $casts = [
        'mutation_date' => 'date',
        'amount'        => 'decimal:2',
        'resolved_at'   => 'datetime',
    ];

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function scopeUnresolved(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    /**
     * Baris uang keluar yang belum dicatat disimpan atau petunjuknya diperbarui,
     * juga yang sudah ada pasangannya: mutasi bulan itu harus lengkap walau
     * Finance belum menekan Catat. Tanda beres yang sudah ada tidak diubah.
     *
     * @param  array<int, array>  $rows     baris mutasi (StatementReader)
     * @param  array<int, array>  $results  hasil MutationMatcher::match untuk baris yang sama
     */
    public static function remember(PaymentAccount $account, array $rows, array $results): void
    {
        $now     = now();
        $records = [];

        foreach ($rows as $index => $row) {
            $result = $results[$index] ?? [];

            if ($row['direction'] !== 'out' || ! in_array($result['status'] ?? null, ['none', 'review', 'sure', 'recorded'], true)) {
                continue;
            }

            $candidate = $result['candidates'][$result['pick'] ?? 0] ?? null;

            $records[] = [
                'payment_account_id' => $account->id,
                'fingerprint'        => $row['key'],
                'mutation_date'      => $row['date'],
                'amount'             => $row['amount'],
                'description'        => $row['description'],
                'note'               => $candidate ? self::pairNote($candidate) : ($result['note'] ?? null),
                'created_at'         => $now,
                'updated_at'         => $now,
            ];
        }

        if ($records !== []) {
            static::upsert($records, ['payment_account_id', 'fingerprint'], ['note', 'updated_at']);
        }
    }

    /** Petunjuk baris yang sudah ada pasangannya. */
    public static function pairNote(array $candidate): string
    {
        return "Ada pasangan: {$candidate['label']}. Klik Cocokkan untuk mencatat.";
    }

    /** Baris mutasi untuk MutationMatcher / MutationRecorder. */
    public function row(): array
    {
        return [
            'key'         => $this->fingerprint,
            'date'        => $this->mutation_date->toDateString(),
            'direction'   => 'out',
            'amount'      => (float) $this->amount,
            'description' => $this->description,
            'balance'     => null,
        ];
    }
}
