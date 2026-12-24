<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentAccount extends Model
{
    use HasFactory;

    protected $table = 'payment_accounts';

    public const TYPE_BANK = 'bank';

    // Petty cash di tangan satu pemegang (account_holder): diisi transfer petty cash, dipakai untuk nota.
    public const TYPE_KAS_KECIL = 'kas_kecil';

    protected $fillable = [
        'name',
        'type',
        'bank_name',
        'account_number',
        'account_holder',
        'initial_balance',
        'current_balance',
        'is_active',
        'notes',
    ];

    protected $attributes = [
        'current_balance' => 0,
        'initial_balance' => 0,
        'is_active' => true,
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($account) {
            // Set initial balance to current_balance if empty
            // (float): cast decimal membuat 0 menjadi "0.00", yang tidak dianggap kosong.
            if ((float) $account->current_balance === 0.0) {
                $account->current_balance = $account->initial_balance ?? 0;
            }
        });
    }

    protected $casts = [
        'initial_balance' => 'decimal:2',
        'current_balance' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    // Relationships
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'payment_account_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'payment_account_id');
    }

    public function advances(): HasMany
    {
        return $this->hasMany(Advance::class, 'payment_account_id');
    }

    // Helpers
    public function getTotalIn(): float
    {
        return (float) $this->transactions()->where('type', 'in')->sum('amount');
    }

    public function getTotalOut(): float
    {
        return (float) $this->transactions()->where('type', 'out')->sum('amount');
    }

    /**
     * Get the available balance - calculates from transactions
     */
    public function getAvailableBalance(): float
    {
        return (float) ($this->initial_balance ?? 0) + $this->getTotalIn() - $this->getTotalOut();
    }

    /**
     * Get the current balance - uses stored field or calculates from transactions
     */
    public function getBalance(): float
    {
        // Try stored current_balance first
        if ($this->current_balance !== null) {
            return (float) $this->current_balance;
        }
        // Fall back to calculated
        return $this->getAvailableBalance();
    }

    /**
     * Sync current_balance from transactions
     */
    public function syncBalanceFromTransactions(): void
    {
        $calculatedBalance = $this->getAvailableBalance();
        $this->updateQuietly([
            'current_balance' => $calculatedBalance,
        ]);
        $this->refresh();
    }

    /**
     * Rekening ERP dari nomor rekening di file mutasi; satu-satunya rekening
     * aktif bila nomornya tidak tertera. Null bila harus dipilih.
     */
    public static function forStatement(?string $number): ?self
    {
        $accounts = self::active()->notKasKecil()->orderBy('name')->get();
        $digits   = preg_replace('/\D/', '', (string) $number);

        if ($digits === '') {
            return $accounts->count() === 1 ? $accounts->first() : null;
        }

        return $accounts->first(function (self $account) use ($digits) {
            $own = preg_replace('/\D/', '', (string) $account->account_number);

            return $own !== '' && ($own === $digits || (strlen($own) >= 6 && strlen($digits) >= 6 && (str_ends_with($own, $digits) || str_ends_with($digits, $own))));
        });
    }

    /**
     * Static method to sync all accounts
     */
    public static function syncAllBalances(): void
    {
        foreach (self::all() as $account) {
            $account->syncBalanceFromTransactions();
        }
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeKasKecil($query)
    {
        return $query->where('type', self::TYPE_KAS_KECIL);
    }

    /** Rekening bank/kas biasa: yang punya mutasi bank. */
    public function scopeNotKasKecil($query)
    {
        return $query->where(fn ($query) => $query->whereNull('type')->orWhere('type', '!=', self::TYPE_KAS_KECIL));
    }

    public function isKasKecil(): bool
    {
        return $this->type === self::TYPE_KAS_KECIL;
    }

    public function scopeInactive($query)
    {
        return $query->where('is_active', false);
    }

    public function scopeHasBalance($query)
    {
        return $query->where('current_balance', '>', 0);
    }

    // Check methods
    public function isBank(): bool
    {
        return !empty($this->bank_name);
    }

    public function isCash(): bool
    {
        return empty($this->bank_name);
    }

    public function getDisplayName(): string
    {
        if ($this->isBank()) {
            return "{$this->bank_name} - {$this->account_number}";
        }
        return $this->name;
    }

    /**
     * Format balance for display
     */
    public function getFormattedBalance(): string
    {
        return 'Rp ' . number_format($this->getBalance(), 0, ',', '.');
    }
}
