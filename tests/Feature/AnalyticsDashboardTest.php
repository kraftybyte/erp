<?php

namespace Tests\Feature;

use App\Filament\Pages\AnalyticsDashboard;
use App\Helpers\Money;
use App\Models\Advance;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Quotation;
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

    /**
     * Pendapatan = uang yang diterima dari invoice menurut tanggal bayar,
     * termasuk bayar sebagian; bukan nilai invoice lunas menurut tanggal dibuat.
     * Belum dibayar = sisa tagihan (DP sebesar DP-nya, pelunasan harga penuh − DP).
     */
    public function test_pendapatan_dari_uang_diterima_dan_sisa_tagihan(): void
    {
        $page     = app(AnalyticsDashboard::class);
        $before   = $page->getRevenueData();
        $overview = $page->getOverviewData()['revenue'];
        $account  = \App\Models\PaymentAccount::create(['name' => 'Rekening Tes ' . Str::random(4), 'bank_name' => 'BCA', 'account_number' => '3', 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true]);
        $pay      = app(\App\Services\InvoicePayment::class);
        $by       = User::first();

        // DP Rp 10 jt dibayar bulan lalu; pelunasan Rp 10 jt lewat jatuh tempo.
        $dp = $this->invoice(['type_payment' => 'dp_50', 'status' => 'pending']);
        $pay->pay($dp, 10_000_000, $account, $by, now()->subMonthNoOverflow()->startOfMonth());
        $this->invoice(['type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id, 'status' => 'pending', 'due_date' => now()->subDays(3)->toDateString()]);
        // Invoice Rp 4 jt baru dibayar Rp 1,5 jt hari ini.
        $partial = $this->invoice(['type_payment' => 'full_payment', 'grand_total' => 4_000_000, 'subtotal' => 4_000_000, 'status' => 'pending']);
        $pay->pay($partial, 1_500_000, $account, $by, now());
        // Lunas tanpa uang masuk (data lama) bukan pendapatan yang diterima.
        $this->invoice(['type_payment' => 'full_payment', 'paid' => 20_000_000, 'status' => 'paid']);

        $after = $page->getRevenueData();
        $delta = fn (string $key) => $after['stats']->{$key} - $before['stats']->{$key};

        $this->assertEqualsWithDelta(11_500_000, $delta('total_revenue'), 1, 'DP 10 jt + bayar sebagian 1,5 jt.');
        $this->assertEqualsWithDelta(1_500_000, $delta('current_month_revenue'), 1, 'DP dibayar bulan lalu.');
        $this->assertEqualsWithDelta(12_500_000, $delta('pending_total'), 1, 'Pelunasan 10 jt + sisa 2,5 jt.');
        $this->assertSame(2, $delta('pending_count'));
        $this->assertEqualsWithDelta(10_000_000, $delta('overdue_total'), 1);
        $this->assertSame(1, $delta('overdue_count'));
        $this->assertSame(1, $after['distribution']->partial_count - $before['distribution']->partial_count);
        $this->assertEqualsWithDelta(11_500_000, $page->getOverviewData()['revenue']['all_time'] - $overview['all_time'], 1);
        $this->assertEqualsWithDelta(12_500_000, $page->getOverviewData()['revenue']['pending'] - $overview['pending'], 1);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = $this->employee('Admin');
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
        Livewire::withQueryParams(['activeTab' => 'revenue'])->test(AnalyticsDashboard::class)
            ->assertSee('Pendapatan diterima (semua)')->assertSee('Belum dibayar')->assertSee('Partial');
        Livewire::test(AnalyticsDashboard::class)->assertSee('Pendapatan diterima (semua)');
        Livewire::test(\App\Filament\Pages\PaymentDashboard::class)->assertSee('Bulan ini, dari nota');
    }

    /** Payment Dashboard memakai aturan uang keluar yang sama: nota, bukan plafon advance; yang ditolak tidak. */
    public function test_payment_dashboard_uang_keluar_dari_nota(): void
    {
        $dash = app(\App\Filament\Pages\PaymentDashboard::class);
        $dash->loadData();
        [$in, $out] = [$dash->totalInThisMonth, $dash->totalOutThisMonth];
        $sari = $this->employee('Sari');

        Advance::create(['user_id' => $sari->id, 'submission_date' => today()->toDateString(), 'category' => 'Produksi', 'amount' => 50_000_000, 'paid' => 0, 'status' => Advance::STATUS_DISETUJUI]);
        $this->expense($sari, 'Transport', 300_000, 'Dibayarkan', today()->toDateString());
        $this->expense($sari, 'Transport', 9_000_000, 'Ditolak', today()->toDateString());
        $account = \App\Models\PaymentAccount::create(['name' => 'Rekening Tes ' . Str::random(4), 'bank_name' => 'BCA', 'account_number' => '4', 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true]);
        \App\Models\Transaction::create(['payment_account_id' => $account->id, 'type' => 'in', 'amount' => 100_000, 'reference_type' => 'advance_return', 'transaction_date' => today()->toDateString(), 'description' => 'Tes']);

        $dash->loadData();

        $this->assertEqualsWithDelta(300_000, $dash->totalOutThisMonth - $out, 1);
        $this->assertEqualsWithDelta(0, $dash->totalInThisMonth - $in, 1, 'Sisa advance yang dikembalikan bukan pemasukan.');
        $this->assertEqualsWithDelta($dash->totalOutThisMonth, $dash->monthlyStats->last()['out'], 1);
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
        $this->assertSame('Dari klien Rp 2 jt · lainnya Rp 500 rb', $report['cards'][0]['note']);
        $this->assertEquals(1_200_000, $report['cards'][1]['value'], 'Nota expense 300 rb + 200 rb (pending ikut), nota advance 600 rb + 100 rb; yang ditolak tidak ikut.');
        $this->assertSame('Expense Rp 500 rb · advance Rp 700 rb', $report['cards'][1]['note']);
        $this->assertEquals(1_300_000, $report['cards'][2]['value']);

        $this->assertSame([
            ['label' => 'Produksi', 'amount' => 700_000.0, 'share' => 58],
            ['label' => 'Transport', 'amount' => 300_000.0, 'share' => 25],
            ['label' => 'Konsumsi', 'amount' => 200_000.0, 'share' => 17],
        ], $report['categories']->all());
        $this->assertSame(['Tes Sari', 'Tes Budi'], $report['people']->pluck('label')->all());
        $this->assertSame(['Sewa kamera', 'Kabel'], $report['items']->pluck('label')->all());
        // Per bulan: hanya bulan yang ada uang masuk/keluarnya. November (advance diajukan dan dicairkan) kosong: keluar menurut nota.
        $this->assertSame(['Des 2019', 'Jan 2020'], $report['trend']->pluck('label')->all());
        $this->assertEquals([600_000, 1_200_000], $report['trend']->pluck('out')->all());
        $this->assertEquals([0, 2_500_000], $report['trend']->pluck('in')->all());

        // Setahun penuh: mulai Januari, jadi Desember 2019 tidak ikut.
        $page->dateTo = '2020-12-31';
        $this->assertSame(['Jan 2020'], $page->getSpendingReport()['trend']->pluck('label')->all());
    }

    /**
     * Cocokkan per bulan: uang keluar rekening dibanding nota, selisihnya
     * "belum ada nota", plus mutasi keluar yang belum ada buktinya. Maret 2020
     * supaya tidak bercampur dengan data lain.
     */
    public function test_cocokkan_per_bulan_keluar_rekening_vs_nota(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = $this->employee('Admin');
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
        $sari    = $this->employee('Sari');
        $account = \App\Models\PaymentAccount::create(['name' => 'Rekening Tes ' . Str::random(4), 'bank_name' => 'BCA', 'account_number' => '5', 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true]);
        $tx      = fn (array $attributes) => \App\Models\Transaction::create($attributes + ['payment_account_id' => $account->id, 'description' => 'Tes']);

        // Advance dibayar 1 jt, notanya baru 600 rb.
        $advance = Advance::create(['user_id' => $sari->id, 'submission_date' => '2020-03-02', 'category' => 'Produksi', 'amount' => 1_000_000, 'paid' => 1_000_000, 'status' => Advance::STATUS_DIBAYARKAN, 'paid_at' => '2020-03-05']);
        $tx(['type' => 'out', 'category' => 'operational', 'reference_type' => 'advance', 'reference_id' => $advance->id, 'amount' => 1_000_000, 'transaction_date' => '2020-03-05']);
        app(RealisasiService::class)->createBatch($advance, ['uploaded_by' => $sari->id], [['name' => 'Sewa kamera', 'quantity' => 1, 'price' => 600_000, 'receipt_date' => '2020-03-10']]);
        // Expense dibayar dari rekening; petty cash 500 rb, notanya 200 rb.
        $paid = $this->expense($sari, 'Transport', 300_000, 'Dibayarkan', '2020-03-03');
        $tx(['type' => 'out', 'category' => 'operational', 'reference_type' => 'expense', 'reference_id' => $paid->id, 'amount' => 300_000, 'transaction_date' => '2020-03-04']);
        $tx(['type' => 'out', 'category' => 'petty_cash', 'reference_type' => 'bank_mutation', 'amount' => 500_000, 'transaction_date' => '2020-03-06']);
        $this->expense($sari, 'Konsumsi', 200_000, 'Pending', '2020-03-07');
        $tx(['type' => 'in', 'category' => 'invoice', 'reference_type' => 'invoice', 'amount' => 2_000_000, 'transaction_date' => '2020-03-15']);
        // Mutasi keluar tanpa bukti: yang sudah beres tidak dihitung.
        foreach ([[150_000, null], [90_000, now()]] as [$amount, $resolved]) {
            \App\Models\UnprovenPayment::create(['payment_account_id' => $account->id, 'fingerprint' => Str::random(40), 'mutation_date' => '2020-03-20', 'amount' => $amount, 'description' => 'TRSF E-BANKING DB', 'resolved_at' => $resolved]);
        }

        $page = app(AnalyticsDashboard::class);
        $page->dateRange = 'custom';
        $page->dateFrom  = '2020-03-01';
        $page->dateTo    = '2020-03-31';
        $march = $page->getSpendingReport()['trend']->firstWhere('key', '2020-03');

        $this->assertEquals([2_000_000, 1_800_000, 1_100_000, 1, 150_000], [$march['in'], $march['bank_out'], $march['out'], $march['unproven'], $march['unproven_amount']]);

        $page->reconMonth = '2020-03';
        $recon = $page->getSpendingReport()['recon'];

        $this->assertSame([['Bayar advance', 1_000_000.0], ['Petty cash', 500_000.0], ['Bayar expense & gaji', 300_000.0]], $recon['bank']->map(fn ($row) => [$row['label'], $row['amount']])->all());
        $this->assertSame([['Nota advance', 600_000.0], ['Nota expense', 500_000.0]], $recon['nota']->map(fn ($row) => [$row['label'], $row['amount']])->all());
        $this->assertSame([[$advance->id, 1_000_000.0, 400_000.0]], $recon['advances']->map(fn ($row) => [$row['advance']->id, $row['paid'], $row['missing']])->all());

        Livewire::withQueryParams(['activeTab' => 'expenses'])->test(AnalyticsDashboard::class)
            ->set('dateRange', 'custom')->set('dateFrom', '2020-03-01')->set('dateTo', '2020-03-31')
            ->assertSee('Cocokkan per bulan')
            ->assertDontSee('Rincian Maret 2020')
            ->set('reconMonth', '2020-03')
            ->assertSee('Rincian Maret 2020')
            ->assertSee('Advance dibayar bulan ini')
            ->assertSee('Lihat dan cocokkan');
    }

    public function test_tab_advance_lama_dibuka_sebagai_laporan_advance_expense(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = $this->employee('Admin');
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        // Petty cash dari mutasi rekening memunculkan tabel perbandingannya.
        $account = \App\Models\PaymentAccount::create(['name' => 'Rekening Tes ' . Str::random(4), 'bank_name' => 'BCA', 'account_number' => '2', 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true]);
        \App\Models\Transaction::create(['payment_account_id' => $account->id, 'type' => 'out', 'category' => 'petty_cash', 'amount' => 2_000_000, 'transaction_date' => today()->toDateString(), 'description' => 'Petty cash: tes']);

        Livewire::withQueryParams(['activeTab' => 'advance_analysis'])
            ->test(AnalyticsDashboard::class)
            ->assertSet('activeTab', 'expenses')
            ->assertSeeHtml('Advance & Expense')
            ->assertSee('Uang keluar untuk apa')
            ->assertSee('Advance yang notanya belum lengkap')
            ->assertSee('Petty cash per bulan')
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
        $this->assertSame(['Diajukan', 'Sudah ada nota', 'Belum ada nota'], array_column($report['cards'], 'label'));
        $this->assertEquals([1_000_000, 900_000, 50_000], array_column($report['cards'], 'value'), 'Belum ada nota = diajukan − nota − dikembalikan.');
        $this->assertSame(['3 struk', 'Setelah dikembalikan Rp 50 rb'], [$report['cards'][1]['note'], $report['cards'][2]['note']]);

        Livewire::withQueryParams(['activeTab' => 'expenses', 'advance' => (string) $advance->id])
            ->test(AnalyticsDashboard::class)
            ->assertSee('Kembali ke semua')
            ->assertSee('Sewa kamera')
            ->assertSee('2 × Rp 100.000')
            ->assertSee('tanggal upload')
            ->assertDontSee('Uang keluar untuk apa')
            ->set('advanceId', '')
            ->assertSee('Uang keluar untuk apa')
            ->assertDontSee('Kembali ke semua');
    }

    public function test_nominal_ringkas(): void
    {
        $this->assertSame(['Rp 950', 'Rp 950 rb', 'Rp 1 jt', 'Rp 12,4 jt', 'Rp 1,3 M'], array_map([Money::class, 'short'], [950, 950_000, 999_500, 12_400_000, 1_250_000_000]));
    }

    /** Setiap tab terbuka pada setiap periode, termasuk tanggal yang dikosongkan atau terbalik. */
    public function test_semua_tab_terbuka_di_semua_periode(): void
    {
        $this->asAdmin();

        foreach (['overview', 'revenue', 'expenses', 'projection', 'transactions', 'pipeline', 'projects', 'assets'] as $tab) {
            $page = Livewire::withQueryParams(['activeTab' => $tab])->test(AnalyticsDashboard::class)->assertOk();

            foreach (['today', 'this_week', 'last_month', 'this_quarter', 'this_year', 'this_month'] as $range) {
                $page->call('setDateRange', $range)->assertOk()->assertSet('dateRange', $range);
            }

            $page->set('dateFrom', '')->assertOk()->assertSet('dateRange', 'custom')->set('dateFrom', '2099-01-01')->assertOk();
        }
    }

    /** Ringkasan, Pendapatan, dan Transaksi mengikuti periode; memindah uang ke Kas Kecil bukan uang keluar. */
    public function test_ringkasan_pendapatan_dan_transaksi_mengikuti_periode(): void
    {
        $page    = $this->january2020();
        $sari    = $this->employee('Sari');
        $account = $this->account('bank');
        $box     = $this->account(\App\Models\PaymentAccount::TYPE_KAS_KECIL);
        $invoice = $this->invoice(['type_payment' => 'full_payment', 'status' => 'pending', 'date' => '2020-01-05']);

        app(\App\Services\InvoicePayment::class)->pay($invoice, 5_000_000, $account, $sari, \Illuminate\Support\Carbon::parse('2020-01-10'));
        $this->expense($sari, 'Transport', 300_000, 'Dibayarkan', '2020-01-12');
        $move = \App\Models\Transaction::create(['payment_account_id' => $account->id, 'type' => 'out', 'amount' => 1_000_000, 'reference_type' => 'manual', 'category' => 'petty_cash', 'transaction_date' => '2020-01-11', 'description' => 'PETTY CASH']);
        \App\Models\Transaction::create(['payment_account_id' => $box->id, 'type' => 'in', 'amount' => 1_000_000, 'reference_type' => 'transfer', 'reference_id' => $move->id, 'transaction_date' => '2020-01-11', 'description' => 'PETTY CASH']);

        $overview = $page->getOverviewData();
        $this->assertEquals([5_000_000, 0, 300_000, 300_000, 0], array_values($overview['money']));
        $this->assertEquals(5_000_000, $overview['revenue']['period']);

        $revenue = $page->getRevenueData();
        $this->assertEquals(5_000_000, $revenue['stats']->period_revenue);
        $this->assertEquals(20_000_000, $revenue['stats']->billed['amount']);
        $this->assertSame([$invoice->id], $revenue['payments']->pluck('invoice.id')->all());

        $bank = $page->getTransactionsData();
        $this->assertEquals(['total_in' => 5_000_000, 'total_out' => 0, 'net' => 5_000_000], $bank['summary']);
        $this->assertEqualsCanonicalizing(['Pembayaran invoice', 'Pindah ke Kas Kecil', 'Pindah dari rekening'], $bank['transactions']->pluck('kind')->all());
        $this->assertEquals(1_000_000, $bank['accounts']->firstWhere('id', $box->id)->period_in);

        $page->dateFrom = '2020-02-01';
        $page->dateTo   = '2020-02-29';
        $this->assertEquals([0, 0, 0, 0, 0], array_values($page->getOverviewData()['money']));
    }

    /** Nilai deal dari invoice (pelunasan tidak dihitung dua kali), atau quotation yang belum tertaut. */
    public function test_pipeline_memakai_nilai_invoice_lalu_quotation(): void
    {
        $page   = $this->january2020();
        $before = $page->getPipelineData();
        $name   = 'PT Pipa ' . Str::random(5);
        $billed = \App\Models\Deal::create(['nama_perusahaan' => $name, 'nama_pic' => 'A', 'status' => 'Dalam Tahap Project']);
        \App\Models\Deal::create(['nama_perusahaan' => $name, 'nama_pic' => 'B', 'status' => 'Negosiasi']);

        $dp = $this->invoice(['deal_id' => $billed->id, 'type_payment' => 'dp_50', 'status' => 'paid']);
        $this->invoice(['deal_id' => $billed->id, 'type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id, 'status' => 'pending']);
        Quotation::create(['uuid' => '#TES/' . Str::random(6), 'nama_perusahaan' => $name, 'nama_pic' => 'B', 'status' => 'Pending', 'grand_total' => 7_000_000, 'date' => '2020-01-03']);

        $after = $page->getPipelineData();
        $this->assertEquals(20_000_000, $after['stages']['Dalam Tahap Project']['value'] - $before['stages']['Dalam Tahap Project']['value']);
        $this->assertEquals(7_000_000, $after['stages']['Negosiasi']['value'] - $before['stages']['Negosiasi']['value']);
        $this->assertEquals(7_000_000, $after['open_value'] - $before['open_value']);
        $this->assertCount(1, $after['quotations']);
    }

    /** Status project = status deal, aset menurut kondisi Baru/Bekas; dulu keduanya selalu nol. */
    public function test_project_dan_aset_memakai_status_yang_ada(): void
    {
        $this->asAdmin();
        $page = $this->january2020();
        $deal = fn (string $status) => \App\Models\Deal::create(['nama_perusahaan' => 'PT Proyek ' . Str::random(4), 'nama_pic' => 'A', 'status' => $status])->id;
        $make = fn (string $status, string $from, string $to) => \App\Models\Project::create(['nama_project' => 'Proyek ' . Str::random(4), 'deal_id' => $deal($status), 'status' => $status, 'timeline_mulai' => $from, 'timeline_selesai' => $to])->id;

        $before  = $page->getProjectsData();
        $late    = $make('Dalam Tahap Project', '2019-11-01', '2019-12-01');
        $done    = $make('Selesai', '2019-12-20', '2020-01-10');
        $oldDone = $make('Selesai', '2019-10-01', '2019-11-01');
        $future  = $make('Negosiasi', '2020-02-01', '2020-03-01');
        $after   = $page->getProjectsData();
        $ids     = $after['all']->pluck('project.id');

        $this->assertSame([2, 1, 1, 1], [$after['total'] - $before['total'], $after['active'] - $before['active'], $after['late'] - $before['late'], $after['completed'] - $before['completed']]);
        $this->assertTrue($ids->contains($late) && $ids->contains($done) && ! $ids->contains($oldDone) && ! $ids->contains($future));

        $assets = $page->getAssetsData();
        $make   = fn (array $attributes) => \App\Models\Asset::create($attributes + ['nama_barang' => 'Kamera', 'pembelian_dari' => 'Marketplace', 'kondisi' => 'Baru', 'harga_barang' => 4_000_000, 'tanggal_pembelian' => '2020-01-15', 'penanggung_jawab_id' => User::value('id')]);
        $make([]);
        $make(['kondisi' => 'Bekas', 'tanggal_pembelian' => '2019-01-15']);
        $make(['tanggal_dilepas' => '2020-06-01']);
        $now = $page->getAssetsData();

        $this->assertSame([2, 1], [$now['total'] - $assets['total'], $now['bought']['count'] - $assets['bought']['count']]);
        $this->assertSame(1, $now['by_condition']['Baru']['count'] - ($assets['by_condition']['Baru']['count'] ?? 0));
    }

    private function asAdmin(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = $this->employee('Admin');
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
    }

    /** Januari 2020 dipakai supaya tidak bercampur dengan data lain. */
    private function january2020(): AnalyticsDashboard
    {
        $page = app(AnalyticsDashboard::class);
        $page->dateFrom = '2020-01-01';
        $page->dateTo   = '2020-01-31';

        return $page;
    }

    private function account(string $type): \App\Models\PaymentAccount
    {
        return \App\Models\PaymentAccount::create(['name' => 'Tes ' . Str::random(4), 'type' => $type, 'bank_name' => 'BCA', 'account_number' => (string) random_int(1000, 9999), 'account_holder' => 'Tes', 'initial_balance' => 0, 'is_active' => true]);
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
