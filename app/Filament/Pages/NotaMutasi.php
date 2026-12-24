<?php

namespace App\Filament\Pages;

use App\Filament\Resources\AdvanceResource;
use App\Filament\Resources\ExpenseResource;
use App\Services\MonthlyMatch;
use App\Services\ReportPeriod;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * Semua transaksi sebulan beserta nota/invoice-nya: balance atau tidak, yang
 * mana yang tidak cocok, dan ada tidaknya di mutasi bank. Hanya membaca;
 * perhitungannya di MonthlyMatch.
 */
class NotaMutasi extends Page
{
    // Akses: izin Shield page_NotaMutasi (Roles → Pages).
    use HasPageShield;

    private const TABS = ['selisih', 'nota', 'keluar', 'masuk'];

    protected static ?string $navigationIcon = 'heroicon-o-scale';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Mutasi vs Nota';

    protected static ?string $title = 'Mutasi vs Nota';

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.pages.nota-mutasi';

    /** "2026-12" */
    #[Url]
    public string $bulan = '';

    #[Url]
    public string $tab = 'selisih';

    // Hanya baris yang belum ada di mutasi.
    #[Url(as: 'belum')]
    public bool $belumAda = false;

    public function mount(): void
    {
        $this->updatedBulan();
        $this->updatedTab();
    }

    public function updatedBulan(): void
    {
        if (! preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $this->bulan)) {
            $this->bulan = now()->format('Y-m');
        }
    }

    public function updatedTab(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'selisih';
        }
    }

    public function geserBulan(int $langkah): void
    {
        $this->bulan = Carbon::createFromFormat('!Y-m', $this->bulan)->addMonthsNoOverflow($langkah)->format('Y-m');
    }

    /** Halaman pengajuan dari kunci baris ("advance:12", "expense:7"). */
    public static function sourceUrl(string $key): ?string
    {
        [$type, $id] = array_pad(explode(':', $key, 2), 2, null);

        return match (true) {
            ! is_numeric($id)   => null,
            $type === 'advance' => AdvanceResource::getUrl('view', ['record' => $id]),
            $type === 'expense' => ExpenseResource::getUrl('view', ['record' => $id]),
            default             => null,
        };
    }

    protected function getViewData(): array
    {
        $month = Carbon::createFromFormat('!Y-m', $this->bulan);
        $data  = app(MonthlyMatch::class)->month(ReportPeriod::between($month, $month->copy()->endOfMonth()));
        $open  = fn (array $row) => in_array($row['status'], ['erp', 'belum'], true);

        return $data + [
            'periode' => $month->locale('id')->translatedFormat('F Y'),
            'rows'    => match ($this->tab) {
                'nota'   => $this->belumAda ? $data['nota']->filter($open) : $data['nota'],
                'keluar' => $this->belumAda ? $data['out']->filter($open) : $data['out'],
                'masuk'  => $this->belumAda ? $data['in']->filter($open) : $data['in'],
                default  => $this->belumAda ? $data['differences']->filter(fn (array $row) => $row['matched'] < $row['expected']) : $data['differences'],
            },
        ];
    }
}
