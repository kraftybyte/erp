<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Transaction extends Model
{
    use HasFactory;

    protected $table = 'transactions';

    const TYPE_IN = 'in';
    const TYPE_OUT = 'out';

    const REFERENCE_EXPENSE = 'expense';
    const REFERENCE_ADVANCE = 'advance';
    const REFERENCE_INVOICE = 'invoice';
    const REFERENCE_MANUAL = 'manual';
    const REFERENCE_DEPOSIT = 'deposit';
    // Uang masuk Kas Kecil dari rekening lain (reference_id = transaksi keluar asalnya): bukan pemasukan.
    const REFERENCE_TRANSFER = 'transfer';
    // Nota realisasi advance yang dipotong dari Kas Kecil (reference_id = realisasi_items.id): mengikuti notanya, lihat KasKecil.
    const REFERENCE_NOTA = 'nota';

    protected $fillable = [
        'payment_account_id',
        'created_by',
        'type',
        'amount',
        'description',
        'reference_type',
        'reference_id',
        'transaction_date',
        'transaction_time',
        'category',
        // Bukti transfer (mis. pengembalian sisa advance). Kolomnya sudah lama ada,
        // tapi tidak pernah masuk fillable sehingga diam-diam dibuang saat disimpan.
        'attachment',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'transaction_date' => 'date',
    ];

    // Relationships
    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class, 'payment_account_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'reference_id');
    }

    public function advance(): BelongsTo
    {
        return $this->belongsTo(Advance::class, 'reference_id');
    }

    // Scopes
    public function scopeIn($query)
    {
        return $query->where('type', self::TYPE_IN);
    }

    /** Transfer petty cash diubah/dihapus: pasangannya di Kas Kecil ikut, supaya saldonya tidak berisi uang yang tidak ada. */
    protected static function booted(): void
    {
        static::updated(function (self $transaction) {
            if ($transaction->wasChanged(['amount', 'transaction_date'])) {
                $transaction->transferIns()->each(function (self $in) use ($transaction) {
                    $in->update(['amount' => $transaction->amount, 'transaction_date' => $transaction->transaction_date]);
                    $in->paymentAccount?->syncBalanceFromTransactions();
                });
            }
        });

        static::deleted(fn (self $transaction) => $transaction->transferIns()->each(function (self $in) {
            $in->delete();
            $in->paymentAccount?->syncBalanceFromTransactions();
        }));
    }

    /** Uang masuk Kas Kecil yang berasal dari transaksi keluar ini. */
    private function transferIns(): \Illuminate\Support\Collection
    {
        return $this->type === self::TYPE_OUT
            ? self::where('reference_type', self::REFERENCE_TRANSFER)->where('reference_id', $this->id)->get()
            : collect();
    }

    /** Tanpa pindah uang antar rekening sendiri (petty cash ke Kas Kecil), kedua sisinya. */
    public function scopeExternal($query)
    {
        return $query->where(fn ($query) => $query->whereNull('reference_type')->orWhere('reference_type', '!=', self::REFERENCE_TRANSFER))
            ->whereNotIn('id', \App\Services\KasKecil::transferSources());
    }

    public function scopeOut($query)
    {
        return $query->where('type', self::TYPE_OUT);
    }

    public function scopeForReference($query, string $type, ?int $id = null)
    {
        $query->where('reference_type', $type);
        if ($id) {
            $query->where('reference_id', $id);
        }
        return $query;
    }

    public function scopeByAccount($query, int $accountId)
    {
        return $query->where('payment_account_id', $accountId);
    }

    public function scopeBetweenDates($query, $start, $end)
    {
        return $query->whereBetween('transaction_date', [$start, $end]);
    }

    // Helpers
    public function isIn(): bool
    {
        return $this->type === self::TYPE_IN;
    }

    public function isOut(): bool
    {
        return $this->type === self::TYPE_OUT;
    }

    public function getSignedAmount(): float
    {
        return $this->isIn() ? (float) $this->amount : -(float) $this->amount;
    }

    public function getReferenceLabel(): string
    {
        if (!$this->reference_type) {
            return 'Manual';
        }

        return match ($this->reference_type) {
            self::REFERENCE_EXPENSE => 'Expense #' . $this->reference_id,
            self::REFERENCE_ADVANCE => 'Advance #' . $this->reference_id,
            self::REFERENCE_INVOICE => 'Invoice ' . ($this->getInvoiceUuid() ?? '#' . $this->reference_id),
            self::REFERENCE_DEPOSIT => 'Deposit',
            self::REFERENCE_NOTA => 'Nota advance',
            default => ucfirst($this->reference_type),
        };
    }

    /**
     * Get invoice UUID for display
     */
    public function getInvoiceUuid(): ?string
    {
        if ($this->reference_type !== self::REFERENCE_INVOICE || !$this->reference_id) {
            return null;
        }

        try {
            $invoice = \App\Models\Invoice::find($this->reference_id);
            return $invoice?->uuid;
        } catch (\Exception $e) {
            return null;
        }
    }

    // Static helpers
    public static function getTypes(): array
    {
        return [
            self::TYPE_IN => 'Masuk (In)',
            self::TYPE_OUT => 'Keluar (Out)',
        ];
    }

    public static function getReferenceTypes(): array
    {
        return [
            self::REFERENCE_EXPENSE => 'Expense',
            self::REFERENCE_ADVANCE => 'Advance',
            self::REFERENCE_INVOICE => 'Invoice',
            self::REFERENCE_MANUAL => 'Manual',
            self::REFERENCE_DEPOSIT => 'Deposit/Top-up',
        ];
    }

    public static function getCategories(): array
    {
        return [
            'invoice' => 'Pemasukan Invoice',
            'deposit' => 'Setoran',
            'operational' => 'Operasional',
            'payroll' => 'Gaji & Honor',
            'marketing' => 'Marketing',
            'office' => 'Kantor',
            'it' => 'IT & Teknologi',
            'utility' => 'Utilitas',
            'withdrawal' => 'Penarikan',
            'transfer' => 'Transfer',
            'payment' => 'Pembayaran',
            'expense' => 'Biaya Operasional',
            'income' => 'Pendapatan',
            'bank_fee' => 'Biaya & Pajak Bank',
            'bank_interest' => 'Bunga / Jasa Giro',
            'other' => 'Lainnya',
        ];
    }
}
