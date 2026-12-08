<?php

namespace Tests\Feature;

use App\Filament\Pages\AnalyticsDashboard;
use App\Helpers\Money;
use App\Models\Advance;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\User;
use App\Services\RealisasiService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Financial Analytics menghitung nilai invoice sebesar yang ditagih:
 * invoice DP sebesar DP-nya, full payment sebesar Total, pelunasan sebesar
 * harga penuh − DP. Satu pekerjaan Rp 20 jt (DP 50% + pelunasan) tidak
 * lagi terhitung Rp 40 jt.
 */
class AnalyticsDashboardTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pendapatan_dan_tagihan_sebesar_yang_ditagih(): void
    {
        $page   = app(AnalyticsDashboard::class);
        $before = $page->getRevenueData();
        $overview = $page->getOverviewData()['revenue'];

        $dp = $this->invoice(['type_payment' => 'dp_50', 'paid' => 10_000_000, 'status' => 'paid']);
        $this->invoice(['type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id, 'status' => 'pending', 'due_date' => now()->subDays(3)->toDateString()]);
        $this->invoice(['type_payment' => 'full_payment', 'grand_total' => 4_000_000, 'subtotal' => 4_000_000, 'status' => 'paid']);

        $after = $page->getRevenueData();

        $this->assertEqualsWithDelta(14_000_000, $after['stats']->total_revenue - $before['stats']->total_revenue, 1, 'DP Rp 10 jt + full Rp 4 jt.');
        $this->assertEqualsWithDelta(10_000_000, $after['stats']->pending_total - $before['stats']->pending_total, 1, 'Pelunasan Rp 20 jt − DP Rp 10 jt.');
        $this->assertEqualsWithDelta(10_000_000, $after['stats']->overdue_total - $before['stats']->overdue_total, 1);
        $this->assertSame(1, $after['stats']->overdue_count - $before['stats']->overdue_count);
        $this->assertEqualsWithDelta(14_000_000, $after['distribution']->paid - $before['distribution']->paid, 1);
        $this->assertEqualsWithDelta(14_000_000, $page->getOverviewData()['revenue']['all_time'] - $overview['all_time'], 1);
    }

    /**
     * Laporan Advance & Expense: yang ditolak tidak dihitung, "sudah keluar" =
     * expense dibayar + advance dicairkan, dibandingkan bulan sebelumnya.
     * Januari 2020 dipakai supaya tidak bercampur dengan data lain.
     */
    public function test_laporan_advance_expense_dalam_bahasa_biasa(): void
    {
        $budi = $this->employee('Budi');
        $sari = $this->employee('Sari');

        $page = app(AnalyticsDashboard::class);
        $page->dateRange = 'custom';
        $page->dateFrom  = '2020-01-01';
        $page->dateTo    = '2020-01-31';
        $openBefore      = $page->getSpendingReport();

        $this->expense($budi, 'Transport', 300_000, 'Dibayarkan', '2020-01-05');
        $this->expense($budi, 'Konsumsi', 200_000, 'Pending', '2020-01-06');
        $this->expense($sari, 'Transport', 9_000_000, 'Ditolak', '2020-01-07');
        $this->expense($sari, 'Transport', 400_000, 'Selesai', '2019-12-10');

        $advance = Advance::create([
            'user_id' => $sari->id, 'submission_date' => '2020-01-10', 'category' => 'Produksi', 'keterangan_advance' => 'Shooting',
            'amount' => 1_000_000, 'paid' => 1_000_000, 'status' => Advance::STATUS_DIBAYARKAN, 'paid_at' => '2020-01-11',
        ]);
        app(RealisasiService::class)->createBatch($advance, ['uploaded_by' => $sari->id], [['name' => 'Sewa kamera', 'quantity' => 1, 'price' => 600_000]]);

        $report = $page->getSpendingReport();

        $this->assertSame('Januari 2020', $report['period']);
        $this->assertEquals(1_300_000, $report['cards'][0]['value'], 'Expense dibayar 300 rb + advance dicairkan 1 jt; yang ditolak tidak ikut.');
        $this->assertSame(['percent' => 225, 'label' => 'Desember 2019'], $report['cards'][0]['change']);
        $this->assertEquals(200_000, $report['cards'][1]['value']);
        $this->assertEquals(400_000, $report['cards'][3]['value'] - $openBefore['cards'][3]['value'], 'Sisa uang muka yang belum dilaporkan.');

        $this->assertSame('Rp 1,3 jt sudah keluar untuk pengeluaran tim: Rp 300 rb penggantian (expense) dan Rp 1 jt uang muka (advance). Naik 225% dari Desember 2019 (Rp 400 rb).', $report['summary'][0]);
        $this->assertSame('Paling banyak untuk Produksi: Rp 1 jt (77% dari yang keluar).', $report['summary'][1]);
        $this->assertSame('1 pengajuan senilai Rp 200 rb masih menunggu persetujuan.', $report['summary'][2]);

        $this->assertSame([['label' => 'Produksi', 'amount' => 1_000_000.0, 'share' => 77], ['label' => 'Transport', 'amount' => 300_000.0, 'share' => 23]], $report['categories']->all());
        $this->assertSame(['Tes Sari', 'Tes Budi'], $report['people']->pluck('label')->all());
        $this->assertSame(['Sewa kamera'], $report['items']->pluck('label')->all());
        $this->assertSame(['Agt 2019', 'Sep 2019', 'Okt 2019', 'Nov 2019', 'Des 2019', 'Jan 2020'], $report['trend']->pluck('label')->all());
        $this->assertEquals([400_000, 1_300_000], $report['trend']->slice(4)->pluck('total')->all());
        $this->assertTrue($report['open']->contains(fn (array $row) => $row['advance']->is($advance)) || $openBefore['open_count'] >= 8);

        // Setahun penuh: tren Januari–Desember.
        $page->dateTo = '2020-12-31';
        $this->assertSame(['Jan 2020', 'Des 2020'], [$page->getSpendingReport()['trend']->first()['label'], $page->getSpendingReport()['trend']->last()['label']]);
    }

    public function test_tab_advance_lama_dibuka_sebagai_laporan_advance_expense(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = $this->employee('Admin');
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        Livewire::withQueryParams(['activeTab' => 'advance_analysis'])
            ->test(AnalyticsDashboard::class)
            ->assertSet('activeTab', 'expenses')
            ->assertSeeHtml('Advance & Expense')
            ->assertSee('Dipakai untuk apa')
            ->assertSee('Uang muka yang belum beres')
            ->assertDontSee('Advance Analysis');
    }

    public function test_nominal_ringkas(): void
    {
        $this->assertSame(['Rp 950', 'Rp 950 rb', 'Rp 1 jt', 'Rp 12,4 jt', 'Rp 1,3 M'], array_map([Money::class, 'short'], [950, 950_000, 999_500, 12_400_000, 1_250_000_000]));
    }

    private function employee(string $name): User
    {
        return User::forceCreate([
            'username' => 'an_' . Str::lower(Str::random(8)), 'firstname' => 'Tes', 'lastname' => $name,
            'email' => Str::lower(Str::random(10)) . '@example.test', 'password' => bcrypt('rahasia'), 'is_active' => true, 'push_enabled' => false,
        ]);
    }

    private function expense(User $owner, string $category, float $amount, string $status, string $date): Expense
    {
        return Expense::create(['user_id' => $owner->id, 'submission_date' => $date, 'category' => $category, 'keterangan_expense' => 'Tes', 'amount' => $amount, 'paid' => 0, 'status' => $status]);
    }

    private function invoice(array $attributes): Invoice
    {
        return Invoice::create($attributes + [
            'uuid'            => '#TES/' . Str::upper(Str::random(8)),
            'user_id'         => User::value('id'),
            'type'            => 'sale',
            'nama_perusahaan' => 'PT Analitik ' . Str::random(4),
            'date'            => now()->toDateString(),
            'due_date'        => now()->addDays(14)->toDateString(),
            'subtotal'        => 20_000_000,
            'total_discount'  => 0,
            'total_vat'       => 0,
            'grand_total'     => 20_000_000,
            'paid'            => 0,
        ]);
    }
}
