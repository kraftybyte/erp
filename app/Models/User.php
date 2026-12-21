<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Traits\HasRoles;
use Althinect\FilamentSpatieRolesPermissions\Concerns\HasSuperAdmin;
use App\Notifications\ResetPassword;


class User extends Authenticatable implements FilamentUser, MustVerifyEmail, HasAvatar, HasName, HasMedia
{
    
    use HasRoles;
    use InteractsWithMedia;
    use HasApiTokens, HasFactory;
    use Notifiable;

    /*
    | Tabel-tabel ini memakai ON DELETE CASCADE ke users: menghapus user ikut
    | menghapus expense, advance, invoice, realisasi, cuti, aset, riwayat task,
    | dst. miliknya. User yang punya data seperti itu tidak bisa dihapus —
    | nonaktifkan saja (is_active).
    */
    private const OWNED_RECORDS = [
        'expenses'               => 'user_id',
        'advances'               => 'user_id',
        'invoices'               => 'user_id',
        'realizasis'             => 'uploaded_by',
        'realisasi_batches'      => 'uploaded_by',
        'purchase_requests'      => 'requested_by',
        'absences'               => 'user_id',
        'assets'                 => 'penanggung_jawab_id',
        'performance_indicators' => 'user_id',
        'announcements'          => 'user_id',
        'budget_logs'            => 'user_id',
        'task_user'              => 'user_id',
        'telegram_receipts'      => 'user_id',
        'connected_accounts'     => 'user_id',
        // Slip gaji adalah catatan keuangan: karyawan yang pernah digaji tidak dihapus.
        'payslips'               => 'user_id',
    ];

    /**
     * Berlaku untuk semua jalur (tombol hapus, hapus massal, kode): batal bila ada
     * data. Dicek sebelum event "deleting", karena listener HasRoles dan media
     * sudah melepas role dan menghapus avatar di event itu.
     */
    public function delete()
    {
        if ($this->exists && $this->hasBusinessRecords()) {
            return false;
        }

        return parent::delete();
    }

    public function hasBusinessRecords(): bool
    {
        foreach (self::OWNED_RECORDS as $table => $column) {
            if (Schema::hasTable($table) && DB::table($table)->where($column, $this->getKey())->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'username',
        'email',
        'firstname',
        'lastname',
        'password',
        'nik',
        'phone',
        'address',
        'position',
        'npwp',
        'division',
        'ktp',
        'file_npwp',
        'is_active',
        'only_assigned_deals',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'push_subscription' => 'array',
        'push_enabled' => 'boolean',
        'telegram_linked_at' => 'datetime',
        'is_active' => 'boolean',
        'only_assigned_deals' => 'boolean',
    ];

    /**
     * Get push subscription as array
     */
    public function getPushSubscription(): ?array
    {
        $subscription = $this->push_subscription;
        if (is_string($subscription)) {
            $subscription = json_decode($subscription, true);
        }
        return $subscription ?: null;
    }

    public function getFilamentName(): string
    {
        return $this->username;
    }


    public function canAccessPanel(Panel $panel): bool
    {
        // Akun nonaktif (karyawan keluar) tidak bisa login; sesi yang masih
        // terbuka ditolak di request berikutnya. Bot Telegram mengecek hal yang sama.
        return $this->is_active !== false;
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->getMedia('avatars')?->first()?->getUrl() ?? $this->getMedia('avatars')?->first()?->getUrl('thumb') ?? null;
    }

    // Define an accessor for the 'name' attribute
    public function getNameAttribute()
    {
        return "{$this->firstname} {$this->lastname}";
    }

    public function getFullNameAttribute() {
       return $this->firstname . ' ' . $this->lastname;
        }

    /** Deal yang boleh dilihat bila only_assigned_deals dicentang (user sales). */
    public function assignedDeals(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Deal::class)->withTimestamps();
    }

    /**
     * ID deal yang boleh dilihat di quotation, invoice, project, dan advance;
     * null = tidak dibatasi. Dicentang tanpa deal = tidak melihat apa pun.
     *
     * @return array<int, int>|null
     */
    public function limitedDealIds(): ?array
    {
        if (! $this->only_assigned_deals) {
            return null;
        }

        return $this->dealIdsCache ??= $this->assignedDeals()->pluck('deals.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Boleh melihat data deal ini? Quotation/invoice lama yang belum punya
     * deal_id dicocokkan lewat nama perusahaan deal yang dipilih.
     */
    public function canSeeDeal(?int $dealId, ?string $company = null): bool
    {
        $deals = $this->limitedDealIds();

        return match (true) {
            $deals === null  => true,
            $dealId !== null => in_array($dealId, $deals, true),
            default          => $company !== null && in_array($company, $this->limitedCompanies(), true),
        };
    }

    /** Batasi query quotation/invoice ke deal yang dipilih (lihat canSeeDeal()). */
    public function limitToDeals(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $deals = $this->limitedDealIds();

        return $deals === null ? $query : $query->where(fn ($q) => $q->whereIn('deal_id', $deals)
            ->orWhere(fn ($q) => $q->whereNull('deal_id')->whereIn('nama_perusahaan', $this->limitedCompanies())));
    }

    /** @return array<int, string> */
    private function limitedCompanies(): array
    {
        return $this->dealCompaniesCache ??= Deal::whereIn('id', $this->limitedDealIds() ?? [])->pluck('nama_perusahaan')->filter()->values()->all();
    }

    /** @var array<int, int>|null */
    private ?array $dealIdsCache = null;

    /** @var array<int, string>|null */
    private ?array $dealCompaniesCache = null;

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(config('filament-shield.super_admin.name'));
    }

    /**
     * Send the password reset notification.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPassword($token));
    }

    public function registerMediaConversions(Media|null $media = null): void
        {
            $this->addMediaConversion('thumb')
                ->fit(Fit::Contain, 300, 300)
                ->nonQueued();
        }
        public function tasks()
        {
            return $this->belongsToMany(Task::class, 'task_user', 'user_id', 'task_id');
        }

        public function purchaseRequests()
        {
            return $this->hasMany(PurchaseRequest::class, 'requested_by');
        }

        
        public function expenses()
        {
            return $this->hasMany(Expense::class);
        }
        
        public function event()
        {
            return $this->hasMany(Event::class);
        }

        public function assets()
        {
            return $this->hasMany(Asset::class, 'penanggung_jawab_id');
        }

        public function absences()
        {
            return $this->hasMany(Absence::class);
        }

        public function advances()
        {
            return $this->hasMany(Advance::class);
        }

        /** Komponen gaji tetap (pendapatan & potongan), disalin ke slip setiap bulan. */
        public function payrollComponents()
        {
            return $this->hasMany(PayrollComponent::class)->orderBy('sort')->orderBy('id');
        }

        public function payslips()
        {
            return $this->hasMany(Payslip::class);
        }

}
