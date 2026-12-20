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
     * Laporan Advance & Expense menghitung pengeluaran dari tanggal bon:
     * expense menurut tanggal struknya, advance menurut tanggal struk item
     * realisasinya (bukan tanggal pengajuan advance atau tanggal batch).
     * Januari 2020 dipakai supaya tidak bercampur dengan data lain.
     */
    public function test_laporan_advance_expense_menurut_tanggal_bon(): void
    {
        $budi = $this->employee('Budi');
        $sari = $this->employee('Sari');

        $page = app(AnalyticsDashboard::class);
        $page->dateRange = 'custom';
        $page->dateFrom  = '2020-01-01';
        $page->dateTo    = '2020-01-31';

        $this->expense($budi, 'Transport', 300_000, 'Dibayarkan', '2020-01-05');
        $this->expense($budi, 'Konsumsi', 200_000, 'Pending', '2020-01-06');
        $this->expense($sari, 'Transport', 9_000_000, 'Ditolak', '2020-01-07');
        $this->expense($sari, 'Transport', 400_000, 'Selesai', '2019-12-10');

        // Diajukan dan dicairkan November; struknya Desember dan Januari.
        $advance = Advance::create([
            'user_id' => $sari->id, 'submission_date' => '2019-11-20', 'category' => 'Produksi', 'keterangan_advance' => 'Shooting',
            'amount' => 1_000_000, 'paid' => 1_000_000, 'status' => Advance::STATUS_DIBAYARKAN, 'paid_at' => '2019-11-21',
        ]);
        app(RealisasiService::class)->createBatch($advance, ['uploaded_by' => $sari->id], [
            ['name' => 'Sewa kamera', 'quantity' => 1, 'price' => 600_000, 'receipt_date' => '2020-01-12'],
            ['name' => 'Lighting', 'quantity' => 1, 'price' => 200_000, 'receipt_date' => '2019-12-28'],
        ]);
        // Item lama tanpa tanggal struk: memakai tanggal batch-nya diunggah.
        $old = app(RealisasiService::class)->createBatch($advance->fresh(), ['uploaded_by' => $sari->id], [['name' => 'Kabel', 'quantity' => 1, 'price' => 100_000]]);
        \App\Models\Realisasi::whereKey($old->id)->update(['created_at' => '2020-01-20 10:00:00']);

        // Uang masuk menurut tanggal bayar; sisa advance yang dikembalikan bukan pemasukan.
        $account = \App\Models\PaymentAccount::create(['name' => 'Rekening Tes ' . Str::random(4), 'bank_name' => 'BCA', 'account_number' => '1', 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true]);
        foreach ([['invoice', 2_000_000], [null, 500_000], ['advance_return', 100_000]] as [$type, $amount]) {
            \App\Models\Transaction::create(['payment_account_id' => $account->id, 'type' => 'in', 'amount' => $amount, 'reference_type' => $type, 'transaction_date' => '2020-01-15', 'description' => 'Tes']);
        }

        $report = $page->getSpendingReport();

        $this->assertSame('Januari 2020', $report['period']);
        $this->assertSame(['Uang masuk', 'Uang keluar', 'Selisih'], array_column($report['cards'], 'label'));
        $this->assertEquals(2_500_000, $report['cards'][0]['value'], 'Pembayaran klien 2 jt + setoran 500 rb; sisa advance tidak.');
        $this->assertSame('Pembayaran klien Rp 2 jt · lainnya Rp 500 rb', $report['cards'][0]['note']);
        $this->assertEquals(1_200_000, $report['cards'][1]['value'], 'Nota expense 300 rb + 200 rb (pending ikut), nota advance 600 rb + 100 rb; yang ditolak tidak ikut.');
        $this->assertSame(['percent' => 100, 'label' => 'Desember 2019'], $report['cards'][1]['change']);
        $this->assertEquals(1_300_000, $report['cards'][2]['value']);

        $this->assertSame([
            'Uang masuk Rp 2,5 jt, uang keluar Rp 1,2 jt: lebih Rp 1,3 jt.',
            'Uang keluar menurut nota: expense Rp 500 rb, advance Rp 700 rb. Naik 100% dari Desember 2019 (Rp 600 rb).',
            'Paling banyak untuk Produksi: Rp 700 rb (58%).',
        ], $report['summary']);

        $this->assertSame([
            ['label' => 'Produksi', 'amount' => 700_000.0, 'share' => 58],
            ['label' => 'Transport', 'amount' => 300_000.0, 'share' => 25],
            ['label' => 'Konsumsi', 'amount' => 200_000.0, 'share' => 17],
        ], $report['categories']->all());
        $this->assertSame(['Tes Sari', 'Tes Budi'], $report['people']->pluck('label')->all());
        $this->assertSame(['Sewa kamera', 'Kabel'], $report['items']->pluck('label')->all());
        $this->assertSame(['Agt 2019', 'Sep 2019', 'Okt 2019', 'Nov 2019', 'Des 2019', 'Jan 2020'], $report['trend']->pluck('label')->all());
        $this->assertEquals([0, 600_000, 1_200_000], $report['trend']->slice(3)->pluck('total')->all(), 'November (advance diajukan dan dicairkan) kosong: keluar menurut nota.');
        $this->assertEquals(2_500_000, $report['trend']->last()['in']);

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

    public function test_laporan_satu_advance_dengan_daftar_struk(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = $this->employee('Admin');
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
        $sari = $this->employee('Sari');

        $advance = Advance::create([
            'user_id' => $sari->id, 'submission_date' => '2019-11-20', 'category' => 'Produksi', 'keterangan_advance' => 'Shooting',
            'amount' => 1_000_000, 'paid' => 1_000_000, 'status' => Advance::STATUS_DIBAYARKAN, 'paid_at' => '2019-11-21',
        ]);
        app(RealisasiService::class)->createBatch($advance, ['uploaded_by' => $sari->id], [
            ['name' => 'Sewa kamera', 'quantity' => 1, 'price' => 600_000, 'receipt_date' => '2020-01-12'],
            ['name' => 'Lighting', 'quantity' => 2, 'price' => 100_000, 'receipt_date' => '2019-12-28'],
        ]);
        $old = app(RealisasiService::class)->createBatch($advance->fresh(), ['uploaded_by' => $sari->id], [['name' => 'Kabel', 'quantity' => 1, 'price' => 100_000]]);
        \App\Models\Realisasi::whereKey($old->id)->update(['created_at' => '2020-01-20 10:00:00']);
        $account = \App\Models\PaymentAccount::create(['name' => 'Rekening Tes ' . Str::random(4), 'bank_name' => 'BCA', 'account_number' => '1', 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true]);
        \App\Models\Transaction::create(['payment_account_id' => $account->id, 'type' => 'in', 'amount' => 50_000, 'reference_type' => 'advance_return', 'reference_id' => $advance->id, 'transaction_date' => '2020-01-25', 'description' => 'Tes']);
        $rejected = Advance::create(['user_id' => $sari->id, 'submission_date' => '2019-11-20', 'category' => 'Produksi', 'amount' => 5_000, 'paid' => 0, 'status' => Advance::STATUS_DITOLAK]);

        $page = app(AnalyticsDashboard::class);
        $this->assertArrayHasKey($advance->id, $page->getAdvanceOptions());
        $this->assertArrayNotHasKey($rejected->id, $page->getAdvanceOptions());
        $this->assertNull($page->getAdvanceReport(), 'Tanpa pilihan: laporan semua advance & expense.');

        $page->advanceId = (string) $advance->id;
        $report = $page->getAdvanceReport();

        $this->assertSame(['Lighting', 'Sewa kamera', 'Kabel'], $report['items']->pluck('name')->all(), 'Urut tanggal struk; tanpa tanggal memakai tanggal batch.');
        $this->assertSame([true, true, false], $report['items']->pluck('dated')->all());
        $this->assertSame('2020-01-20', $report['items'][2]['date']);
        $this->assertSame(1, $report['undated']);
        $this->assertSame('28 Des 2019 – 12 Jan 2020', $report['range']);
        $this->assertSame(['Diajukan', 'Nota masuk', 'Sisa', 'Dibayar ke pengaju'], array_column($report['cards'], 'label'));
        $this->assertEquals([1_000_000, 900_000, 50_000, 1_000_000], array_column($report['cards'], 'value'), 'Sisa = diajukan − nota − dikembalikan.');
        $this->assertSame('3 struk di 2 batch', $report['cards'][1]['note']);

        Livewire::withQueryParams(['activeTab' => 'expenses', 'advance' => (string) $advance->id])
            ->test(AnalyticsDashboard::class)
            ->assertSee('Advance #' . $advance->id)
            ->assertSee('Sewa kamera')
            ->assertSee('Total nota')
            ->assertDontSee('Dipakai untuk apa')
            ->set('advanceId', '')
            ->assertSee('Dipakai untuk apa')
            ->assertDontSee('Total nota');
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
