# CLAUDE.md - ERP Creative

> This file provides AI context for working with the ERP Creative codebase.
> Always read this file before starting work.

## Quick Start

1. **Read the PRD** at `docs/PRD-ERP-CREATIVE.md` for complete business context
2. **Read the Summary** at `docs/ERP-CODEBASE-SUMMARY.md` for technical overview
3. **Key files** are documented in the Summary

## Project Type

- **Framework**: Laravel 11 + Filament v3 (Admin Panel)
- **Purpose**: ERP for Digital Marketing Agency (ERP Creative)
- **Language**: PHP 8.3+

## Key Context for AI

### Business Domain
- CRM: Leads → Deal → Quotation → Invoice → Contract
- Project Management: Deal → Project → Task (Kanban)
- Finance: Expense, Advance, Budget tracking
- HR: Employee, Absence management
- Social Media / Meta Ads: removed 2026-10-30 (tables stay in the DB, code is gone)

### Important Patterns

```php
// UUID Generation
$prefix = '#DG/';
$datePart = now()->format('my') . '/';
// Format: #DG/YYMM/XXXXX

// Role Check
$user->hasRole(['Director', 'Finance', 'super_admin'])

// Token Encryption
'access_token' => 'encrypted' // in $casts array

// Soft Deletes
use Illuminate\Database\Eloquent\SoftDeletes;

// Observer Pattern
protected static function boot() {
    parent::boot();
    static::observe(TaskObserver::class);
}
```

### Access control (Filament Shield) — wajib
Setiap halaman/resource ERP aksesnya lewat izin Shield (Settings → Roles), bukan nama peran di kode:
- Resource: policy di `app/Policies/{Model}Policy.php` yang memeriksa `$user->can('view_any_{entity}')` dst. (entity = nama resource, mis. `bank::mutation`).
- Page: `use HasPageShield;` (izin `page_{NamaClass}`).
- Widget: `use HasWidgetShield;` (izin `widget_{NamaClass}`).
- Cakupan data dan tombol: izin tambahan lewat `getPermissionPrefixes()` (`view_all_{entity}` = data semua orang, `approve_{entity}`, `view_profit_project`), batasi di `getEloquentQuery()` supaya URL edit ikut tertutup. Dijaga `ShieldCoverageTest`.
- Halaman baru atau yang dipindah ke Shield: sertakan migrasi yang membuat izinnya dan memberikannya ke peran yang memang perlu akses (contoh: `2026_11_11_110000_link_pages_to_shield_permissions.php`), supaya tidak ada yang terkunci setelah deploy. super_admin selalu lolos lewat gate Shield.

### Navigation Groups
- CRM → Leads, Client, Product, Quotation, Contract
- Project → Project, Task Kanban, Timeline
- Finance → Expense, Advance, Budget, Invoice, Analytics (tab Proyeksi Advance: uang yang masih dibutuhkan advance per bulan project selesai + sisa plafon, `app/Services/AdvanceProjection.php`), Faktur (rekap faktur pajak keluaran + nota/struk masukan), Mutasi Rekening (riwayat mutasi yang dicatat lewat /mutasi di bot keuangan; logika di `app/Services/BankStatement/`), Pembayaran tanpa bukti (uang keluar di mutasi yang belum ada nota/expense/advance-nya; tersimpan saat mutasi diunggah, hilang saat dicatat; Unggah struk memasukkan notanya ke expense/advance sekaligus mencatat mutasinya, `UnprovenReceipt`), Mutasi vs Nota (`NotaMutasi`, sebulan: uang keluar di mutasi bank vs total nota, yang tidak cocok, semua nota/transaksi/invoice dan ada tidaknya di mutasi; `app/Services/MonthlyMatch.php`)
- HR → Employee (bagian Gaji: komponen tetap per karyawan), Absence, Slip Gaji (slip bulanan draft → final & kirim Telegram → dibayar; logika di `app/Services/Payroll.php`, jadwal `gaji:buat`, pengaturan di Settings → General → Gaji)

### Color Helper Usage
```php
ColorHelper::status($status)      // generic status
ColorHelper::dealStatus($status)  // deal-specific
ColorHelper::absenceCategory($cat) // absence category
```

### Critical Services
- `ContractTemplateService` - Generates contract HTML
- `MetricsEngine` - Financial metrics calculation
- `ReportPdfBuilder` + `ReportPdf` (`pdf/report.blade.php`) - semua export PDF berbentuk sama: angka besar, batang pembagian, batang per kelompok, tabel rincian. Export baru: susun isinya di `ReportPdfBuilder`, tombolnya `pdfExportAction()` dari `ExportsTableToExcel`
- `KasKecil` - Petty cash per pemegang. Dengan setting `kas_kecil_nota`, nota realisasi/expense langsung memotong Kas Kecil pada tanggal struk (`syncAdvance`/`syncExpense`, transaksi `reference_type = nota`); advance hanya plafon sebagai acuan, tidak menahan nota. Mutasi bank yang cocok dengan nota memindahkan potongannya ke rekening bank, tanggal nota tetap (`notaFromBank`/`expenseFromBank`). Setting `nota_account_id` = rekening bank yang dipotong langsung tanpa Kas Kecil (`KasKecil::bankAccount`; kolom `kas_kecil_id` lalu berisi rekening bank itu); transfer petty cash di mutasi hanya ditandai

## File Locations

| Type | Location |
|------|----------|
| Models | `app/Models/` |
| Resources | `app/Filament/Resources/` |
| Services | `app/Services/` |
| Pages | `app/Filament/Pages/` |
| Settings | `app/Settings/` |
| Helpers | `app/Helpers/` |
| Observers | `app/Observers/` |
| Routes | `routes/web.php` |

## Commands

```bash
# Run migrations
php artisan migrate

# Clear cache
php artisan cache:clear

# Rebuild assets
npm run dev
php artisan view:clear

# Generate keys
php artisan key:generate

# Pindah ke website lain di CWP (Control Web Panel): kode, .env (APP_KEY), database,
# upload, dan vendor disalin dari server lama lewat SSH; server lama hanya dibaca.
bash scripts/migrate-cwp.sh                 # di server CWP (sebaiknya root)
bash scripts/migrate-cwp.sh update <folder> # perbarui kode situs CWP
# ERP versi lama yang sudah terpasang (datanya tetap): backup → kode baru → composer update → migrate,
# gagal di langkah mana pun = otomatis kembali; backup di ~/erp-upgrade.
bash scripts/migrate-cwp.sh upgrade <folder>
bash scripts/migrate-cwp.sh rollback <folder>

# Scheduled reminders (app/Console/Kernel.php); the server needs a cron every minute
bash scripts/schedule-run.sh          # = php artisan schedule:run
php artisan ringkasan:pagi --dry-run  # preview the morning brief without sending
```

## Common Fixes

1. **PDF not showing**: Run `php artisan view:clear && php artisan cache:clear`
2. **Token errors**: Check APP_KEY in .env (re-encrypt tokens if changed)
3. **Widget not loading**: Check widget class extends correctly
4. **Kanban not working**: Verify TaskStages enum has all status values

## Environment Variables

Key `.env` variables:
- `APP_KEY` - For token encryption
- `MAIL_MAILER` - Mail configuration
- `FILESYSTEM_DISK` - Storage driver
- `DB_CONNECTION` - Database type

## Testing Commands

```bash
# Run tests
php artisan test

# Check routes
php artisan route:list

# Check permissions
php artisan permission:cache-reset
```