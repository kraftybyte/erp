<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\BankMutation;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BankStatement\MutationMatcher;
use App\Services\BankStatement\MutationRecorder;
use App\Services\BankStatement\StatementReader;
use App\Settings\IntegrationSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Mutasi rekening di bot keuangan: dibaca (CSV/Excel tanpa AI, PDF/foto lewat
 * Gemini), dicocokkan dengan invoice/expense/advance, lalu dicatat setelah
 * Finance menekan Catat. Nominal sengaja ganjil supaya tidak bertabrakan
 * dengan data yang sudah ada di database.
 */
class BankStatementTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET = 'rahasia-bot-finance';

    private int $chatId = 990_000_303;

    private int $updateId = 0;

    private PaymentAccount $account;

    private string $accountNumber;

    private string $client;

    private string $csv = '';

    private ?array $gemini = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-08 10:00:00');

        IntegrationSettings::fake([
            'gemini_api_key'          => null,
            'gemini_model'            => 'gemini-3.5-flash-lite',
            'telegram_bot_token'      => '111:PENGAJUAN',
            'telegram_webhook_secret' => 'rahasia-bot-pengajuan',
            'finance_bot_token'       => '222:FINANCE',
            'finance_webhook_secret'  => self::SECRET,
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        // Izin Shield Director/Finance untuk bot, seperti instalasi yang sudah dimigrasi.
        (require database_path('migrations/2026_11_13_130000_grant_finance_bot_permissions.php'))->up();
        Cache::forget("telegram:finance-mutasi:{$this->chatId}");

        $this->fakeTelegram();

        $this->client        = 'PT Kilau ' . Str::upper(Str::random(5)) . ' Nusantara';
        $this->accountNumber = (string) random_int(1_000_000_000, 9_999_999_999);
        $this->account       = PaymentAccount::create([
            'name'            => 'Rekening Mutasi ' . Str::upper(Str::random(4)),
            'bank_name'       => 'BCA',
            'account_number'  => $this->accountNumber,
            'account_holder'  => 'Tes',
            'initial_balance' => 0,
            'is_active'       => true,
        ]);
    }

    // =================================================================
    // Membaca file
    // =================================================================

    public function test_csv_klikbca_terbaca_lengkap_dan_saldo_cocok(): void
    {
        $statement = $this->read($this->klikBca([
            ['03/11', 'TRSF E-BANKING CR 0311/FTSCY/WS95051 15437219.00 PT NESTORY INDONESIA', 15_437_219, 'CR'],
            ['04/11', 'TRSF E-BANKING DB 0411/FTFVA/WS95031 BUDI SANTOSO', 500_123, 'DB'],
            ['05/11', 'BIAYA ADM', 10_000, 'DB'],
        ], opening: 10_000_000));

        $this->assertSame($this->accountNumber, $statement['account_number']);
        $this->assertSame(['2026-11-01', '2026-11-07'], [$statement['period_start'], $statement['period_end']]);
        $this->assertSame('tabel', $statement['source']);
        $this->assertCount(3, $statement['rows']);
        $this->assertSame(['2026-11-03', 15_437_219.0, 'in'], [$statement['rows'][0]['date'], $statement['rows'][0]['amount'], $statement['rows'][0]['direction']]);
        $this->assertSame(['2026-11-04', 500_123.0, 'out'], [$statement['rows'][1]['date'], $statement['rows'][1]['amount'], $statement['rows'][1]['direction']]);
        $this->assertSame('ok', $statement['check']['status']);
    }

    public function test_csv_kolom_debet_kredit_format_indonesia_dan_saldo_per_baris(): void
    {
        $csv = "Tanggal;Keterangan;Debet;Kredit;Saldo\n03/11/2026;Setoran dari PT Maju;;1.500.000,00;11.500.000,00\n04/11/2026;Transfer ke Andi;250.000,00;;11.250.000,00\n05/11/2026;Transfer ke Sari;100.000,00;;11.150.000,00\n";

        $statement = $this->read($csv);

        $this->assertCount(3, $statement['rows']);
        $this->assertSame([1_500_000.0, 'in'], [$statement['rows'][0]['amount'], $statement['rows'][0]['direction']]);
        $this->assertSame([250_000.0, 'out', 11_250_000.0], [$statement['rows'][1]['amount'], $statement['rows'][1]['direction'], $statement['rows'][1]['balance']]);
        $this->assertSame(['ok', 'saldo per baris'], [$statement['check']['status'], $statement['check']['method']]);
    }

    public function test_excel_dibaca_dari_nilai_asli_bukan_format_tampilan(): void
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([
            ['Tanggal Transaksi', 'Keterangan', 'Debit', 'Kredit', 'Saldo'],
            [ExcelDate::stringToExcel('2026-11-01'), 'TRANSFER DARI PT ALFA', null, 2_750_000.5, 12_750_000.5],
            [ExcelDate::stringToExcel('2026-11-02'), 'TRANSFER KE BUDI', 750_000, null, 12_000_000.5],
        ]);
        // Format tanggal ala AS (bulan/hari) tidak boleh membalik tanggalnya.
        $sheet->getStyle('A2:A3')->getNumberFormat()->setFormatCode('m/d/yyyy');

        $path = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        (new Xlsx($book))->save($path);
        $statement = $this->read(file_get_contents($path), 'mutasi.xlsx');
        @unlink($path);

        $this->assertSame(['2026-11-01', 2_750_000.5, 'in'], [$statement['rows'][0]['date'], $statement['rows'][0]['amount'], $statement['rows'][0]['direction']]);
        $this->assertSame(['2026-11-02', 750_000.0, 'out'], [$statement['rows'][1]['date'], $statement['rows'][1]['amount'], $statement['rows'][1]['direction']]);
        $this->assertSame('ok', $statement['check']['status']);
    }

    public function test_saldo_akhir_yang_tidak_cocok_terdeteksi(): void
    {
        $statement = $this->read($this->klikBca([
            ['03/11', 'SETORAN TUNAI', 1_000_000, 'CR'],
        ], opening: 10_000_000, closing: 12_000_000));

        $this->assertSame('mismatch', $statement['check']['status']);
        $this->assertEquals(-1_000_000, $statement['check']['difference']);
    }

    public function test_pdf_atau_foto_dibaca_gemini(): void
    {
        IntegrationSettings::fake([
            'gemini_api_key'          => 'kunci-tes',
            'gemini_model'            => 'gemini-3.5-flash-lite',
            'telegram_bot_token'      => '111:PENGAJUAN',
            'telegram_webhook_secret' => 'rahasia-bot-pengajuan',
            'finance_bot_token'       => '222:FINANCE',
            'finance_webhook_secret'  => self::SECRET,
        ]);
        $this->gemini = [
            'bank'            => 'BCA',
            'account_number'  => '888-011-4477',
            'period_start'    => '2026-11-01',
            'period_end'      => '2026-11-30',
            'opening_balance' => 1_000_000,
            'closing_balance' => 1_400_000,
            'rows'            => [
                ['date' => '2026-11-03', 'description' => 'TRSF E-BANKING CR PT ALFA', 'amount' => 500_000, 'direction' => 'in', 'balance' => 1_500_000],
                ['date' => '2026-11-04', 'description' => 'BIAYA ADM', 'amount' => 100_000, 'direction' => 'out', 'balance' => 1_400_000],
                ['date' => 'tidak jelas', 'description' => '???', 'amount' => 0, 'direction' => 'in', 'balance' => null],
            ],
        ];

        $statement = $this->read('%PDF-1.4 tes', 'rekening-koran.pdf');

        $this->assertSame(['BCA', '8880114477', 'ai'], [$statement['bank'], $statement['account_number'], $statement['source']]);
        $this->assertCount(2, $statement['rows']);
        $this->assertSame(1, $statement['skipped']);
        $this->assertSame('ok', $statement['check']['status']);
    }

    public function test_e_statement_bca_pdf_dibaca_tanpa_ai(): void
    {
        // E-statement BCA tiruan berisi data palsu: terenkripsi AES-256 tanpa password seperti
        // aslinya, kolom nominal ditulis terpisah dari keterangan, dua halaman, ringkasan di akhir.
        // Kunci Gemini kosong (setUp): bila pembaca BCA gagal, file ini tidak terbaca sama sekali.
        $statement = $this->read(file_get_contents(base_path('tests/fixtures/bca-estatement.pdf')), 'ESTATEMENT_1234567890_202610.pdf');

        $this->assertSame(
            ['BCA', '1234567890', '2026-10-01', '2026-10-31', 10_000_000.0, 10_720_000.0, 'pdf', 'ok', 0],
            [$statement['bank'], $statement['account_number'], $statement['period_start'], $statement['period_end'], $statement['opening'], $statement['closing'], $statement['source'], $statement['check']['status'], $statement['skipped']],
        );
        $this->assertSame([
            ['2026-10-02', 'in', 2_500_000.0, 'TRSF E-BANKING CR 0210/FTSCY/WS95051 · 2500000.00 · DP LOGO PI/ · 0130105/00002 · BUDI KARYA MANDIRI', null],
            ['2026-10-02', 'out', 750_000.0, 'TRSF E-BANKING DB 0210/FTSCY/WS95051 · 750000.00 · PETTY CASH · ANDI PRATAMA', 11_750_000.0],
            ['2026-10-05', 'out', 30_000.0, 'BIAYA ADM', null],
            ['2026-10-05', 'out', 1_000_000.0, 'BI-FAST DB BIF TRANSFER KE 014 SITI AMINAH KBB', 10_720_000.0],
        ], array_map(fn ($row) => [$row['date'], $row['direction'], $row['amount'], $row['description'], $row['balance']], $statement['rows']));

        $bca = \App\Services\BankStatement\BcaDescription::parse($statement['rows'][0]['description']);
        $this->assertSame(['DP LOGO PI/ 0130105/00002', 'BUDI KARYA MANDIRI'], [$bca['remark'], $bca['sender']]);
    }

    public function test_angka_dan_tanggal_dari_berbagai_bank(): void
    {
        $reader = app(StatementReader::class);

        foreach ([
            ['1,500,000.00 CR', 1_500_000.0, 'CR'],
            ['1.500.000,00', 1_500_000.0, null],
            ['Rp 1.500.000', 1_500_000.0, null],
            ['250000', 250_000.0, null],
            ['12,345.67 DB', 12_345.67, 'DB'],
            ['1.234', 1_234.0, null],
            ['15,5', 15.5, null],
        ] as [$text, $value, $suffix]) {
            $this->assertSame([$value, $suffix], array_slice($reader->money($text), 0, 2), $text);
        }

        $this->assertTrue($reader->money('-250.000')[2], 'Tanda minus berarti keluar.');
        $this->assertSame('2026-11-03', $reader->date("'03/11", 2026));
        $this->assertSame('2026-11-03', $reader->date('03/11/26', null));
        $this->assertSame('2026-11-03', $reader->date('3 Nov 2026', null));
        $this->assertSame('2026-08-17', $reader->date('17 Agt', 2026));
        $this->assertSame('2025-12-28', $reader->date('28/12', null), 'Tanpa tahun dan periode: Desember di bulan November berarti tahun lalu.');
        $this->assertNull($reader->date('PEND', 2026));
    }

    public function test_file_yang_bukan_mutasi_ditolak(): void
    {
        $result = app(StatementReader::class)->read("\x00\x01\x02 bukan apa-apa", 'acak.bin');

        $this->assertStringContainsString('Format file belum didukung', $result['error']);
    }

    // =================================================================
    // Mencocokkan
    // =================================================================

    public function test_uang_masuk_dengan_nama_klien_pasti_cocok(): void
    {
        $invoice = $this->invoice(15_437_219);

        $result = $this->match([$this->row('in', 15_437_219, 'TRSF E-BANKING CR 0311/FTSCY/WS95051 ' . strtoupper($this->client))])[0];

        $this->assertSame('sure', $result['status']);
        $this->assertSame([['type' => 'invoice', 'id' => $invoice->id, 'amount' => 15_437_219.0]], $result['candidates'][$result['pick']]['targets']);
    }

    public function test_tanpa_nama_hanya_pasti_bila_nominalnya_khas_dan_satu_satunya(): void
    {
        $this->invoice(15_437_221);
        $this->invoice(15_430_000);

        $khas  = $this->match([$this->row('in', 15_437_221, 'SETORAN TUNAI')])[0];
        $bulat = $this->match([$this->row('in', 15_430_000, 'SETORAN TUNAI')])[0];

        $this->assertSame('sure', $khas['status'], 'Nominal tidak bulat dan hanya satu tagihan: hampir pasti.');
        $this->assertLessThanOrEqual(88, $khas['candidates'][0]['confidence']);
        $this->assertContains('✗ nama/nomor tidak ada di berita transfer', $khas['candidates'][0]['reasons']);

        $this->assertSame('review', $bulat['status'], 'Nominal bulat tanpa nama bisa kebetulan.');
        $this->assertLessThanOrEqual(70, $bulat['candidates'][0]['confidence']);
    }

    public function test_berita_yang_menyebut_klien_lain_melemahkan_kandidat(): void
    {
        $other  = 'CV Beda ' . Str::upper(Str::random(5)) . ' Abadi';
        $target = $this->invoice(9_876_543);
        $this->invoice(1_111_119, ['nama_perusahaan' => $other]);

        // Nominal sama dengan invoice klien A, tapi berita menyebut klien B.
        $result = $this->match([$this->row('in', 9_876_543, 'TRSF E-BANKING CR ' . strtoupper($other))])[0];

        $this->assertNotSame('sure', $result['status']);
        $candidate = collect($result['candidates'])->firstWhere(fn ($candidate) => $candidate['targets'][0]['id'] === $target->id);
        $this->assertTrue(collect($candidate['reasons'])->contains(fn ($reason) => str_starts_with($reason, '✗ berita menyebut klien lain')));
    }

    public function test_dp_persen_dari_total_invoice_dikenali(): void
    {
        $invoice = $this->invoice(12_345_670);

        $result = $this->match([$this->row('in', 6_172_835, 'TRSF E-BANKING CR ' . strtoupper($this->client))])[0];

        $this->assertSame('sure', $result['status']);
        $this->assertSame($invoice->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
        $this->assertStringContainsString('DP 50%', $result['candidates'][$result['pick']]['reasons'][0]);
    }

    public function test_dua_invoice_bernominal_sama_dipilih_yang_namanya_cocok(): void
    {
        $other  = $this->invoice(7_777_313, ['nama_perusahaan' => 'CV Lain ' . Str::upper(Str::random(5)) . ' Sentosa']);
        $target = $this->invoice(7_777_313);

        $result = $this->match([$this->row('in', 7_777_313, 'BI-FAST CR ' . strtoupper($this->client))])[0];

        $this->assertSame('sure', $result['status']);
        $this->assertSame($target->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
        $this->assertNotSame($other->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
    }

    public function test_nomor_invoice_di_berita_transfer(): void
    {
        $invoice = $this->invoice(9_123_457, ['uuid' => '#SC/0132611/' . random_int(70000, 79999), 'nama_perusahaan' => 'CV Tanpa ' . Str::upper(Str::random(6))]);
        $code    = substr($invoice->uuid, 4, 7);
        $seq     = substr($invoice->uuid, -5);

        $result = $this->match([$this->row('in', 9_123_457, "TRSF E-BANKING CR PEMBAYARAN INV SC {$code} {$seq}")])[0];

        $this->assertSame('sure', $result['status']);
        $this->assertSame($invoice->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
    }

    public function test_satu_transfer_untuk_dua_invoice_klien_yang_sama(): void
    {
        $first  = $this->invoice(3_100_003);
        $second = $this->invoice(4_200_007);

        $result = $this->match([$this->row('in', 7_300_010, 'TRSF E-BANKING CR ' . strtoupper($this->client))])[0];

        $this->assertSame('sure', $result['status']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column($result['candidates'][$result['pick']]['targets'], 'id'));
    }

    public function test_pembayaran_sebagian_dan_potongan_pph23_perlu_dipilih(): void
    {
        // DPP 10.000.000 + PPN 11% = 11.100.000; dipotong PPh 23 2% × DPP = 200.000.
        $pph = $this->invoice(11_100_000, ['subtotal' => 10_000_000, 'total_vat' => 1_100_000, 'total_discount' => 0]);

        $results = $this->match([
            $this->row('in', 10_900_000, 'TRSF E-BANKING CR ' . strtoupper($this->client)),
            $this->row('in', 3_000_000, 'TRSF E-BANKING CR DP ' . strtoupper($this->client)),
        ]);

        $this->assertSame('sure', $results[0]['status'], 'Potongan PPh 23 yang pas + nama klien: pasti.');
        $this->assertStringContainsString('PPh 23', $results[0]['candidates'][0]['note']);
        $this->assertSame($pph->id, $results[0]['candidates'][0]['targets'][0]['id']);

        // "DP" di berita: dibaca sebagai uang muka, tapi invoice yang sama sudah
        // dilunasi baris pertama, jadi baris ini ditinjau.
        $this->assertSame('review', $results[1]['status']);
        $this->assertStringContainsString('pembayaran DP 27%', $results[1]['candidates'][0]['note']);
        $this->assertStringContainsString('melebihi sisa tagihan', $results[1]['note']);
    }

    public function test_retainer_bernominal_sama_dipilih_invoice_terdekat_sebelum_transfer(): void
    {
        $september = $this->invoice(8_888_819, ['date' => '2026-09-01', 'due_date' => '2026-09-15']);
        $oktober   = $this->invoice(8_888_819, ['date' => '2026-10-28', 'due_date' => '2026-11-04']);

        $result = $this->match([$this->row('in', 8_888_819, 'TRSF E-BANKING CR ' . strtoupper($this->client), '2026-11-03')])[0];

        $this->assertSame('sure', $result['status']);
        $this->assertSame($oktober->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
        $this->assertNotSame($september->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
        $this->assertStringContainsString('dipilih yang tanggalnya paling dekat sebelum transfer', $result['candidates'][$result['pick']]['note']);
        $this->assertSame(6, $result['candidates'][$result['pick']]['days']);
    }

    public function test_tanggal_invoice_yang_berdekatan_tetap_ditanyakan_dan_diurutkan(): void
    {
        $this->invoice(8_888_821, ['date' => '2026-10-28']);
        $closer = $this->invoice(8_888_821, ['date' => '2026-10-31']);

        $result = $this->match([$this->row('in', 8_888_821, 'TRSF E-BANKING CR ' . strtoupper($this->client), '2026-11-03')])[0];

        $this->assertSame('review', $result['status'], 'Selisih 3 hari belum cukup jelas untuk dipilih sendiri.');
        $this->assertSame($closer->id, $result['candidates'][0]['targets'][0]['id'], 'Yang tanggalnya terdekat di urutan pertama.');
    }

    public function test_nominal_sama_tanpa_nama_diurutkan_dari_tanggal_terdekat(): void
    {
        $this->invoice(8_888_823, ['date' => '2026-07-01', 'nama_perusahaan' => 'CV Lama ' . Str::upper(Str::random(5))]);
        $recent = $this->invoice(8_888_823, ['date' => '2026-11-01', 'nama_perusahaan' => 'CV Baru ' . Str::upper(Str::random(5))]);

        $result = $this->match([$this->row('in', 8_888_823, 'SETORAN TUNAI', '2026-11-03')])[0];

        $this->assertSame('review', $result['status']);
        $this->assertSame($recent->id, $result['candidates'][0]['targets'][0]['id']);
    }

    public function test_pengajuan_bernominal_sama_dipilih_yang_terdekat(): void
    {
        $budi = $this->employee('Budiman', 'Santosa');
        $this->expense($budi, 333_337)->update(['submission_date' => '2026-10-01']);
        $recent = $this->expense($budi, 333_337);
        $recent->update(['submission_date' => '2026-11-02']);

        $result = $this->match([$this->row('out', 333_337, 'TRSF E-BANKING DB BUDIMAN SANTOSA', '2026-11-03')])[0];

        $this->assertSame('sure', $result['status']);
        $this->assertSame($recent->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
    }

    public function test_layar_tinjau_menampilkan_jarak_tanggal_invoice(): void
    {
        $this->user('Finance');
        $invoice = $this->invoice(15_440_000, ['date' => '2026-10-28', 'type_payment' => 'dp_50', 'grand_total' => 30_880_000, 'subtotal' => 30_880_000]);
        $invoice->invoicesItems()->create(['item' => 'Booth pameran 3x3', 'qty' => 1, 'price' => 30_000_000, 'total' => 30_000_000]);
        $invoice->invoicesItems()->create(['item' => 'Cetak banner', 'qty' => 2, 'price' => 440_000, 'total' => 880_000]);

        $this->sendDocument($this->klikBca([['03/11', 'SETORAN TUNAI', 15_440_000, 'CR']], opening: 0));
        $this->send($this->tap('mut:rev'));
        $this->assertStringContainsString('🗓 28 Okt 2026 · jatuh tempo 20 Nov · DP 50%', $this->lastText());
        $this->assertStringContainsString('💰 Ditagih Rp 15.440.000 (DP 50% dari Rp 30.880.000) · terbayar Rp 0 · sisa Rp 15.440.000', $this->lastText());
        $this->assertStringContainsString('📦 Booth pameran 3x3 — Rp 30.000.000', $this->lastText());
        $this->assertStringContainsString('📦 Cetak banner — 2 × Rp 440.000', $this->lastText());

        $this->assertStringContainsString('invoice dibuat 6 hari sebelum transfer', $this->lastText());
        $this->assertStringContainsString('nominal = sisa tagihan Rp 15.440.000 persis', $this->lastText());
        $this->assertMatchesRegularExpression('/<b>Pilihan 1<\/b> — <b>\d+%<\/b>/', $this->lastText());
        $this->assertStringContainsString('✍️ Masuk <b>Rp 15.440.000</b> → <b>LUNAS</b>', $this->lastText());

        // Ringkasan: satu blok per mutasi, mutasi → invoice dengan rincian dan akibatnya.
        $this->send($this->tap('mut:pick:0:0'));
        $text = $this->lastText();
        $this->assertStringContainsString("\n\n<b>1) 3 Nov 2026 ⬇️ Rp 15.440.000</b> <i>(dipilih)</i>\n💬 SETORAN TUNAI\n➡️ <b>Invoice {$invoice->uuid}</b>", $text);
        $this->assertStringContainsString('   🗓 28 Okt 2026 · jatuh tempo 20 Nov · DP 50%', $text);
        $this->assertStringContainsString('   📦 Cetak banner — 2 × Rp 440.000', $text);
        $this->assertStringContainsString('   ✍️ Masuk <b>Rp 15.440.000</b> → <b>LUNAS</b>', $text);
        $this->assertStringContainsString('🎯 Yakin <b>', $text);
    }

    public function test_invoice_dp_dan_pelunasan_dibaca_dari_yang_ditagih(): void
    {
        $this->user('Finance');

        // Invoice DP 50%: Total = harga penuh Rp 20.014.000, yang ditagih Rp 10.007.000.
        $dp = $this->invoice(20_014_000, ['type_payment' => 'dp_50']);

        // 30% dari harga penuh bukan "DP 30%" untuk invoice yang sudah berupa DP.
        $loose = $this->match([$this->row('in', 6_004_200, 'SETORAN TUNAI')])[0];
        $this->assertFalse(collect($loose['candidates'])->contains(fn ($c) => ($c['targets'][0]['id'] ?? null) === $dp->id));

        // "DP" di berita dengan nominal kurang: tetap pembayaran sebagian dari DP-nya.
        $partial = $this->match([$this->row('in', 4_000_000, 'TRSF E-BANKING CR DP ' . strtoupper($this->client))])[0];
        $this->assertStringContainsString('pembayaran sebagian; sisa setelah ini Rp 6.007.000', $partial['candidates'][0]['note']);

        // Pelunasan tertaut ke DP yang sudah lunas: ditagih harga penuh − DP.
        $dp->update(['paid' => 10_007_000, 'status' => 'paid']);
        $final = $this->invoice(20_014_000, ['type_payment' => 'final_payment', 'parent_invoice_id' => $dp->id]);

        $result = $this->match([$this->row('in', 10_007_000, 'TRSF E-BANKING CR ' . strtoupper($this->client))])[0];
        $this->assertSame('sure', $result['status']);
        $this->assertSame($final->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
        $this->assertContains('✓ nominal = sisa tagihan Rp 10.007.000 persis', $result['candidates'][$result['pick']]['reasons']);

        $this->sendDocument($this->klikBca([['03/11', 'TRSF E-BANKING CR ' . strtoupper($this->client), 10_007_000, 'CR']], opening: 0));
        $this->assertStringContainsString("💰 Ditagih Rp 10.007.000 (pelunasan: Rp 20.014.000 − DP 50% Rp 10.007.000 {$dp->uuid}) · terbayar Rp 0 · sisa Rp 10.007.000", $this->lastText());
        $this->assertStringContainsString('✍️ Masuk <b>Rp 10.007.000</b> → <b>LUNAS</b>', $this->lastText());
    }

    public function test_uang_keluar_ke_expense_dan_advance_karyawan(): void
    {
        $budi    = $this->employee('Budiman', 'Santosa');
        $expense = $this->expense($budi, 487_313);
        $advance = $this->advance($budi, 2_345_671);

        $results = $this->match([
            $this->row('out', 487_313, 'TRSF E-BANKING DB 0411/FTFVA/WS95031 BUDIMAN SANTOSA'),
            $this->row('out', 2_345_671, 'BI-FAST DB BIF TRANSFER KE 014 BUDIMAN SANTOSA'),
        ]);

        $this->assertSame(['sure', 'sure'], [$results[0]['status'], $results[1]['status']]);
        $this->assertSame([['type' => 'expense', 'id' => $expense->id, 'amount' => 487_313.0]], $results[0]['candidates'][$results[0]['pick']]['targets']);
        $this->assertSame([['type' => 'advance', 'id' => $advance->id, 'amount' => 2_345_671.0]], $results[1]['candidates'][$results[1]['pick']]['targets']);
    }

    public function test_gaji_petty_cash_dan_transfer_vendor_dicocokkan_ke_nota_advance(): void
    {
        $finance = $this->user('Finance');
        $suffix  = Str::upper(Str::random(4));
        $project = \App\Models\Project::create(['nama_project' => "Galeri Zamrud{$suffix}", 'nama_perusahaan' => "PT Uji{$suffix}", 'status' => 'in_progress']);
        $advance = Advance::create([
            'user_id' => $finance->id, 'project_id' => $project->id, 'submission_date' => '2026-10-20', 'category' => 'Project Support',
            'keterangan_advance' => 'Produksi signage', 'amount' => 5_000_000, 'paid' => 5_000_000, 'status' => Advance::STATUS_DIBAYARKAN, 'paid_at' => '2026-10-21',
        ]);
        app(\App\Services\RealisasiService::class)->createBatch($advance, ['uploaded_by' => $finance->id], [
            ['name' => "Plat galvanis Warsono{$suffix}", 'quantity' => 1, 'price' => 427_313, 'receipt_date' => '2026-11-03'],
        ]);
        $nota = \App\Models\RealisasiItem::where('name', "Plat galvanis Warsono{$suffix}")->sole();

        $rows = [
            $this->row('out', 5_150_313, 'TRSF E-BANKING DB 0311/FTSCY/WS95051  5150313.00  SALARY SIGNCARE NOV 2026  AGUS PRASETYO'),
            $this->row('out', 715_313, 'TRSF E-BANKING DB 0311/FTSCY/WS95051  715313.00  LEMBURAN 2-7NOV26  AGUS PRASETYO'),
            $this->row('out', 2_000_313, 'TRSF E-BANKING DB 0311/FTSCY/WS95051  2000313.00  PETTY CASH  SLAMET RAHARJO'),
            $this->row('out', 427_313, "TRSF E-BANKING DB 0311/FTSCY/WS95051  427313.00  PLAT GALVANIS  WARSONO{$suffix} PLAT"),
            $this->row('out', 1_917_313, "TRSF E-BANKING DB 0311/FTSCY/WS95051  1917313.00  TERMIN 2 ZAMRUD{$suffix}  DIAN PERMANA"),
            $this->row('out', 3_017_313, 'TRSF E-BANKING DB 0311/FTSCY/WS95051  3017313.00  FEE SIGNCARE FREELANCE OCT 2026  RINA'),
        ];
        $results = $this->match($rows);
        $picked  = fn (int $i) => $results[$i]['candidates'][$results[$i]['pick']]['targets'][0];

        $this->assertSame(['sure', 'sure', 'sure', 'sure', 'none', 'sure'], array_column($results, 'status'));
        $this->assertSame(['new_expense', 'Gaji', 'SALARY SIGNCARE NOV 2026 · AGUS PRASETYO'], [$picked(0)['type'], $picked(0)['category'], $picked(0)['description']]);
        $this->assertSame(['new_expense', 'Lembur'], [$picked(1)['type'], $picked(1)['category']]);
        $this->assertSame('petty_cash', $picked(2)['type']);
        $this->assertSame(['nota', $nota->id, $advance->id], [$picked(3)['type'], $picked(3)['id'], $picked(3)['advance_id']]);
        $this->assertSame(['new_expense', 'Fee Freelance'], [$picked(5)['type'], $picked(5)['category']]);
        $this->assertStringContainsString("Kemungkinan project: PT Uji{$suffix} | Galeri Zamrud{$suffix}", $results[4]['note'], 'Project yang disebut di berita.');

        // Dicatat: tanpa notifikasi pengajuan; nota hanya dikaitkan, tanpa transaksi.
        $notifications = \Illuminate\Notifications\DatabaseNotification::count();
        $items         = array_map(fn (int $i) => ['row' => $rows[$i], 'targets' => [$picked($i)]], [0, 1, 2, 3, 5]);
        $outcome       = app(MutationRecorder::class)->record($this->account, $finance, $items, 'unggahan-tes');

        $this->assertCount(5, $outcome['recorded']);
        $this->assertSame([], $outcome['failed']);
        $this->assertSame($notifications, \Illuminate\Notifications\DatabaseNotification::count());

        $salary = Expense::find($outcome['recorded'][0]['targets'][0]['id']);
        $this->assertSame(['Gaji', 'Dibayarkan', 5_150_313.0, '2026-11-03', $finance->id], [$salary->category, $salary->status, (float) $salary->paid, $salary->submission_date->toDateString(), $salary->user_id]);
        $this->assertSame(1, Transaction::where('category', 'petty_cash')->where('payment_account_id', $this->account->id)->where('amount', 2_000_313)->count());
        $this->assertNull($outcome['recorded'][3]['targets'][0]['transaction_id'] ?? null);
        $this->assertEquals(-(5_150_313 + 715_313 + 2_000_313 + 3_017_313), $this->account->fresh()->current_balance, 'Transfer vendor yang dikaitkan ke nota tidak mengubah saldo.');

        // Nota yang sudah dikaitkan tidak ditawarkan untuk transfer lain.
        $again = $this->match([$this->row('out', 427_313, "TRSF E-BANKING DB 0411/FTSCY/WS95051  427313.00  PLAT GALVANIS  WARSONO{$suffix} PLAT", '2026-11-04')]);
        $this->assertSame('none', $again[0]['status']);
        $this->assertStringContainsString("vendor ini ada di nota project itu", $again[0]['note']);

        // Petty cash November: diterima 2.000.313; dipakai = expense kantor + nota yang tidak dibayar lewat transfer vendor.
        Expense::create(['user_id' => $finance->id, 'submission_date' => '2026-11-05', 'category' => 'Operasional Kantor', 'keterangan_expense' => 'Galon', 'amount' => 300_000, 'status' => 'Pending']);
        app(\App\Services\RealisasiService::class)->createBatch($advance->fresh(), ['uploaded_by' => $finance->id], [
            ['name' => 'Baut dan kabel', 'quantity' => 1, 'price' => 150_000, 'receipt_date' => '2026-11-06'],
        ]);
        $page            = app(\App\Filament\Pages\AnalyticsDashboard::class);
        $page->dateRange = 'custom';
        $page->dateFrom  = '2026-11-01';
        $page->dateTo    = '2026-11-30';
        $november        = collect($page->getSpendingReport()['petty'])->firstWhere('label', 'Nov 2026');

        $this->assertEquals(2_000_313, $november['received']);
        $other = (float) Expense::whereBetween('submission_date', ['2026-11-01', '2026-11-30'])->where('status', '!=', 'Ditolak')
            ->whereNotIn('category', \App\Enums\FinanceCategory::payroll())->whereNotIn('id', Transaction::where('reference_type', 'expense')->select('reference_id'))->sum('amount');
        $this->assertEqualsWithDelta($other, $november['expense'], 1, 'Gaji/lembur/fee dan expense yang dibayar dari rekening tidak ikut.');
        $this->assertGreaterThanOrEqual(150_000, $november['nota']);
        $this->assertEqualsWithDelta($november['received'] - $november['expense'] - $november['nota'], $november['difference'], 1);
    }

    /**
     * Kas Kecil per pemegang: transfer petty cash pindah dari rekening bank ke
     * Kas Kecil yang namanya ada di berita transfer (tanpa nama: dipilih
     * sendiri). Pindah uang bukan pemasukan/pengeluaran; yang dibayar dari Kas
     * Kecil yang dihitung keluar. Petty cash lama dimasukkan lewat tombol.
     */
    public function test_petty_cash_pindah_ke_kas_kecil_pemegangnya(): void
    {
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $finance = $this->user('super_admin');
        $this->actingAs($finance);
        $box     = fn (string $holder) => PaymentAccount::create(['name' => "Kas Kecil {$holder}", 'type' => PaymentAccount::TYPE_KAS_KECIL, 'account_holder' => $holder, 'initial_balance' => 0, 'is_active' => true]);
        $slamet  = $box('Slamet Raharjo');
        $andi    = $box('Andi Wijaya');
        // Dicatat sebelum Kas Kecil ada.
        $legacy  = Transaction::create(['payment_account_id' => $this->account->id, 'type' => 'out', 'category' => 'petty_cash', 'reference_type' => 'bank_mutation', 'amount' => 750_000, 'transaction_date' => '2026-11-01', 'description' => 'Petty cash: lama']);

        $rows = [
            $this->row('out', 2_000_313, 'TRSF E-BANKING DB 0311/FTSCY/WS95051  2000313.00  PETTY CASH  SLAMET RAHARJO'),
            $this->row('out', 500_000, 'TRSF E-BANKING DB 0311/FTSCY/WS95051  500000.00  PETTY CASH OPERASIONAL'),
        ];
        $results = $this->match($rows);
        $boxOf   = fn (array $candidate) => $candidate['targets'][0]['kas_kecil_id'] ?? null;

        $this->assertSame(['sure', 'review'], array_column($results, 'status'));
        $this->assertSame($slamet->id, $boxOf($results[0]['candidates'][0]), 'Nama pemegang di berita transfer.');
        $this->assertNull($results[1]['pick'], 'Tanpa nama pemegang: dipilih sendiri.');
        $toAndi = collect($results[1]['candidates'])->first(fn (array $candidate) => $boxOf($candidate) === $andi->id);
        $this->assertNotNull($toAndi);
        $this->assertNotContains($slamet->id, PaymentAccount::active()->notKasKecil()->pluck('id'), 'Kas Kecil tidak dipilih untuk mutasi bank.');

        $outcome = app(MutationRecorder::class)->record($this->account, $finance, [
            ['row' => $rows[0], 'targets' => $results[0]['candidates'][0]['targets']],
            ['row' => $rows[1], 'targets' => $toAndi['targets']],
        ], 'unggahan-tes');

        $this->assertSame([], $outcome['failed']);
        $this->assertEquals(-(750_000 + 2_000_313 + 500_000), $this->account->fresh()->current_balance);
        $this->assertEquals([2_000_313, 500_000], [$slamet->fresh()->current_balance, $andi->fresh()->current_balance]);

        // Expense dibayar dari Kas Kecil: itu yang dihitung keluar.
        $expense = Expense::create(['user_id' => $finance->id, 'submission_date' => '2026-11-04', 'category' => 'Operasional Kantor', 'keterangan_expense' => 'Galon', 'amount' => 300_000, 'paid' => 0, 'status' => 'Disetujui']);
        app(\App\Services\Payout::class)->expense($expense, 300_000, $slamet, $finance, [], \Illuminate\Support\Carbon::parse('2026-11-04'));

        $november = \App\Services\ReportPeriod::between(\Illuminate\Support\Carbon::parse('2026-11-01'), \Illuminate\Support\Carbon::parse('2026-11-30'));
        $ours     = [$this->account->id, $slamet->id, $andi->id];
        $bankOut  = \App\Services\MoneyFlow::bankOutLines($november)->filter(fn (array $line) => in_array($line['date'], ['2026-11-01', '2026-11-03', '2026-11-04'], true));
        $this->assertContains(['Dari Kas Kecil', 300_000.0], $bankOut->map(fn (array $line) => [$line['label'], $line['amount']])->all());
        $this->assertFalse($bankOut->contains(fn (array $line) => in_array($line['amount'], [2_000_313.0, 500_000.0], true)), 'Pindah ke Kas Kecil bukan uang keluar.');
        $this->assertSame(0, Transaction::external()->whereIn('payment_account_id', $ours)->whereIn('amount', [2_000_313, 500_000])->count());

        // Petty cash lama: dipilih lewat tombol di halaman Kas Kecil.
        $this->assertTrue(\App\Services\KasKecil::unclaimed()->whereKey($legacy->id)->exists());
        \Livewire\Livewire::test(\App\Filament\Resources\PaymentAccountResource\Pages\ViewPaymentAccount::class, ['record' => $andi->getRouteKey()])
            ->assertActionVisible('claimPettyCash')
            ->callAction('claimPettyCash', data: ['ids' => [$legacy->id]])
            ->assertHasNoActionErrors();
        $this->assertEquals(500_000 + 750_000, $andi->fresh()->current_balance);
        $this->assertFalse(\App\Services\KasKecil::unclaimed()->whereKey($legacy->id)->exists());
        \Livewire\Livewire::test(\App\Filament\Resources\PaymentAccountResource\Pages\ViewPaymentAccount::class, ['record' => $this->account->getRouteKey()])
            ->assertActionHidden('claimPettyCash');

        // Saldo Kas Kecil akhir November di tabel Cocokkan per bulan.
        $page            = app(\App\Filament\Pages\AnalyticsDashboard::class);
        $page->dateRange = 'custom';
        $page->dateFrom  = '2026-11-01';
        $page->dateTo    = '2026-11-30';
        $row             = $page->getSpendingReport()['trend']->firstWhere('key', '2026-11');
        $others          = (float) PaymentAccount::kasKecil()->whereNotIn('id', [$slamet->id, $andi->id])->get()->sum(fn ($account) => $account->getAvailableBalance());
        $this->assertEqualsWithDelta(2_000_313 + 500_000 + 750_000 - 300_000 + $others, $row['kas_kecil'], 1);

        // Transaksi bank diubah lalu dihapus: pasangannya di Kas Kecil ikut.
        $legacy->refresh()->update(['amount' => 700_000, 'transaction_date' => '2026-11-02']);
        $this->assertEquals(500_000 + 700_000, $andi->fresh()->current_balance);
        $this->assertSame('2026-11-02', Transaction::where('reference_type', 'transfer')->where('reference_id', $legacy->id)->sole()->transaction_date->toDateString());
        $legacy->delete();
        $this->assertEquals(500_000, $andi->fresh()->current_balance);
        $this->assertSame(0, Transaction::where('reference_type', 'transfer')->where('reference_id', $legacy->id)->count());

        // Form: Kas Kecil wajib punya pemegang.
        $create = \Livewire\Livewire::test(\App\Filament\Resources\PaymentAccountResource\Pages\CreatePaymentAccount::class)
            ->fillForm(['name' => 'Kas Kecil Rina', 'type' => PaymentAccount::TYPE_KAS_KECIL, 'initial_balance' => 0]);
        $create->call('create')->assertHasFormErrors(['account_holder' => 'required']);
        $create->fillForm(['account_holder' => 'Rina'])->call('create')->assertHasNoFormErrors();
        $this->assertSame(['kas_kecil', 'Rina'], PaymentAccount::where('name', 'Kas Kecil Rina')->get(['type', 'account_holder'])->map(fn ($a) => [$a->type, $a->account_holder])->sole());
    }

    public function test_biaya_dan_bunga_bank_dilewati_tapi_nama_orang_tidak(): void
    {
        $results = $this->match([
            $this->row('out', 10_000, 'BIAYA ADM'),
            $this->row('out', 2_500, 'PAJAK BUNGA'),
            $this->row('in', 1_234, 'BUNGA TABUNGAN'),
            $this->row('in', 1_111_317, 'TRSF E-BANKING CR BUNGA LESTARI'),
        ]);

        $this->assertSame(['fee', 'fee', 'fee', 'none'], array_column($results, 'status'));
    }

    public function test_transaksi_yang_sudah_dicatat_manual_dilewati(): void
    {
        $invoice = $this->invoice(6_543_217);
        Transaction::create([
            'payment_account_id' => $this->account->id,
            'type'               => 'in',
            'category'           => 'invoice',
            'amount'             => 6_543_217,
            'reference_type'     => 'invoice',
            'reference_id'       => $invoice->id,
            'transaction_date'   => '2026-11-06',
            'description'        => "Pembayaran Invoice {$invoice->uuid} dari {$this->client}",
        ]);

        $result = $this->match([$this->row('in', 6_543_217, 'TRSF E-BANKING CR ' . strtoupper($this->client), '2026-11-03')])[0];

        $this->assertSame('recorded', $result['status']);
        $this->assertStringContainsString('Sudah tercatat di ERP', $result['note']);
    }

    public function test_pembayaran_yang_dicatat_manual_dikaitkan_dan_tanggalnya_ikut_mutasi(): void
    {
        $finance = $this->user('Finance');
        $advance = $this->advance($this->employee('Budiman', 'Santosa'), 2_345_671);
        // Tombol Bayar di ERP ditekan tanggal 7; uangnya keluar dari bank tanggal 4.
        app(\App\Services\Payout::class)->advance($advance, 2_345_671, $this->account, $finance, [], \Illuminate\Support\Carbon::parse('2026-11-07'));

        $this->sendDocument($this->klikBca([
            ['04/11', 'TRSF E-BANKING DB 0411/FTFVA/WS95031 BUDIMAN SANTOSA', 2_345_671, 'DB'],
        ], opening: 3_000_000));

        $this->assertStringContainsString('🔗 <b>Sudah tercatat di ERP (1)</b>', $this->lastText());
        $this->assertButton('mut:ok');
        $this->send($this->tap('mut:ok'));

        $this->assertStringContainsString('1 pembayaran yang sudah tercatat', $this->lastText());
        $payment = Transaction::where('reference_type', 'advance')->where('reference_id', $advance->id)->sole();
        $this->assertSame('2026-11-04', $payment->transaction_date->toDateString(), 'Tidak dicatat dua kali; tanggalnya ikut bank.');
        $this->assertSame('2026-11-04', $advance->fresh()->paid_at->toDateString());
        $this->assertEquals(-2_345_671, $this->account->fresh()->current_balance);

        $mutation = BankMutation::where('payment_account_id', $this->account->id)->sole();
        $this->assertSame([$payment->id, true], [$mutation->targets[0]['transaction_id'], $mutation->targets[0]['linked']]);
        $this->assertSame([], \App\Services\PaymentDate::options($advance), 'Tanggal dari mutasi tidak diubah dari ERP.');
    }

    // =================================================================
    // Mencatat
    // =================================================================

    public function test_mencatat_invoice_expense_dan_advance_dengan_tanggal_mutasi(): void
    {
        $user    = $this->user('Finance');
        $budi    = $this->employee('Budiman', 'Santosa');
        $invoice = $this->invoice(15_437_219);
        $expense = $this->expense($budi, 487_313);
        $advance = $this->advance($budi, 2_345_671);

        $in      = $this->row('in', 15_437_219, 'TRSF CR ' . $this->client, '2026-11-03');
        $out     = $this->row('out', 487_313, 'TRSF DB BUDIMAN', '2026-11-04');
        $payout  = $this->row('out', 2_345_671, 'BI-FAST BUDIMAN', '2026-11-05');
        $outcome = app(MutationRecorder::class)->record($this->account, $user, [
            ['row' => $in, 'targets' => [['type' => 'invoice', 'id' => $invoice->id, 'amount' => 15_437_219]]],
            ['row' => $out, 'targets' => [['type' => 'expense', 'id' => $expense->id, 'amount' => 487_313]]],
            ['row' => $payout, 'targets' => [['type' => 'advance', 'id' => $advance->id, 'amount' => 2_345_671]]],
        ], 'unggahan-tes');

        $this->assertCount(3, $outcome['recorded']);
        $this->assertSame([], $outcome['failed']);

        $this->assertSame('paid', $invoice->fresh()->status);
        $transaction = Transaction::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->sole();
        $this->assertSame('2026-11-03', $transaction->transaction_date->toDateString());
        $this->assertStringContainsString('(mutasi rekening)', $transaction->description);

        $expense->refresh();
        $this->assertSame(['Dibayarkan', 487_313.0], [$expense->status, (float) $expense->paid]);
        $this->assertStringStartsWith('Mutasi 04/11/2026: TRSF DB BUDIMAN', $expense->reference);

        $advance->refresh();
        $this->assertSame(['Dibayarkan', '2026-11-05'], [$advance->status, $advance->paid_at->toDateString()]);

        $this->assertEquals(15_437_219 - 487_313 - 2_345_671, $this->account->fresh()->current_balance);
        $this->assertSame(3, BankMutation::where('payment_account_id', $this->account->id)->count());
        $this->assertNotNull(BankMutation::where('fingerprint', $in['key'])->sole()->targets[0]['transaction_id']);
    }

    public function test_potongan_pph23_dicatat_lunas_tanpa_uang_masuk_tambahan(): void
    {
        $user    = $this->user('Finance');
        $invoice = $this->invoice(11_100_000, ['subtotal' => 10_000_000, 'total_vat' => 1_100_000, 'total_discount' => 0]);
        $row     = $this->row('in', 10_900_000, 'TRSF E-BANKING CR ' . strtoupper($this->client));

        $candidate = $this->match([$row])[0]['candidates'][0];
        $this->assertSame(['type' => 'invoice', 'id' => $invoice->id, 'amount' => 10_900_000.0, 'withholding' => 200_000.0, 'withholding_label' => 'PPh 23'], $candidate['targets'][0]);

        $outcome = app(MutationRecorder::class)->record($this->account, $user, [['row' => $row, 'targets' => $candidate['targets']]], 'pph');
        $this->assertSame([], $outcome['failed']);

        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertEquals(11_100_000, $invoice->paid);
        $this->assertEquals(10_900_000, Transaction::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->sum('amount'), 'Hanya uang yang benar-benar masuk.');
        $this->assertEquals(200_000, $invoice->invoiceMetas()->where('key', 'withholding')->value('value'));
        $this->assertEquals(10_900_000, $this->account->fresh()->current_balance);
    }

    public function test_biaya_bank_bisa_ikut_dicatat_supaya_saldo_sama_dengan_bank(): void
    {
        $this->user('Finance');
        $this->account->update(['initial_balance' => 1_000_000]);
        $this->account->syncBalanceFromTransactions();
        $invoice = $this->invoice(15_437_235);

        $this->sendDocument($this->klikBca([
            ['03/11', 'TRSF E-BANKING CR ' . strtoupper($this->client), 15_437_235, 'CR'],
            ['05/11', 'BIAYA ADM', 10_000, 'DB'],
        ], opening: 1_000_000));

        $this->assertStringContainsString('Siap dicatat (1)', $this->lastText());
        $this->assertButton('mut:fees');

        $this->send($this->tap('mut:fees'));
        $this->assertStringContainsString('Siap dicatat (2)', $this->lastText());
        $this->assertStringContainsString('Biaya / pajak bank', $this->lastText());

        $this->send($this->tap('mut:ok'));

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertEquals(10_000, Transaction::where('payment_account_id', $this->account->id)->where('category', 'bank_fee')->sole()->amount);
        $this->assertEquals(1_000_000 + 15_437_235 - 10_000, $this->account->fresh()->current_balance);
        $this->assertStringContainsString('1 biaya/pajak bank dicatat', $this->lastText());
        $this->assertStringContainsString('saldo akhir di mutasi Rp 16.427.235 ✅', $this->lastText());
    }

    public function test_keterangan_bca_diurai_tanpa_kode_transaksi(): void
    {
        $transfer = \App\Services\BankStatement\BcaDescription::parse('TRSF E-BANKING CR 0311/FTSCY/WS95051 15000000.00 INV SC0132611 00012 PT NESTORY INDO');
        $this->assertSame(['transfer BCA', 15_000_000.0, 'INV SC0132611 00012 PT NESTORY INDO'], [$transfer['kind'], $transfer['echo'], $transfer['counterparty']]);

        $bifast = \App\Services\BankStatement\BcaDescription::parse('BI-FAST CR BIF TRANSFER DR 014 BUDI SANTOSO');
        $this->assertSame(['BI-FAST', '014', 'BUDI SANTOSO'], [$bifast['kind'], $bifast['bank'], $bifast['counterparty']]);

        $this->assertSame(['budi', 'santoso'], \App\Services\BankStatement\BcaDescription::nameWords('PEMBAYARAN DP BUDI SANTOSO'));
        $this->assertTrue(\App\Services\BankStatement\BcaDescription::sameSender(['budi', 'santoso'], ['budi', 'santos']), 'Nama terpotong BCA tetap sama.');
        $this->assertFalse(\App\Services\BankStatement\BcaDescription::sameSender(['budi', 'santoso'], ['budi', 'hartono']));
    }

    public function test_pengirim_yang_pernah_membayar_dikenali_walau_namanya_beda(): void
    {
        $user  = $this->user('Finance');
        $first = $this->invoice(5_100_000);
        $row   = $this->row('in', 5_100_000, 'BI-FAST CR BIF TRANSFER DR 014 HENDRA WIJAYAKUSUMA', '2026-10-25');

        // Pertama kali: nama pengirim (PIC, rekening pribadi) tidak ada di invoice.
        $this->assertSame('review', $this->match([$row])[0]['status']);
        app(MutationRecorder::class)->record($this->account, $user, [['row' => $row, 'targets' => [['type' => 'invoice', 'id' => $first->id, 'amount' => 5_100_000]]]], 'a');

        // Berikutnya: pengirim yang sama untuk invoice klien yang sama langsung pasti.
        $second = $this->invoice(6_200_000);
        $result = $this->match([$this->row('in', 6_200_000, 'BI-FAST CR BIF TRANSFER DR 014 HENDRA WIJAYAKUSUMA')])[0];

        $this->assertSame('sure', $result['status']);
        $this->assertSame($second->id, $result['candidates'][$result['pick']]['targets'][0]['id']);
        $this->assertContains('✓ pengirim ini pernah membayar invoice klien yang sama', $result['candidates'][$result['pick']]['reasons']);
    }

    public function test_nomor_po_dan_nama_di_deal_dikenali(): void
    {
        $deal    = \App\Models\Deal::forceCreate(['nama_perusahaan' => 'PT Sinar Galaksi ' . Str::upper(Str::random(4)), 'nama_pic' => 'Rina', 'alamat' => 'Jl. Tes']);
        $byDeal  = $this->invoice(7_333_337, ['nama_perusahaan' => 'Nama Lain Di Invoice', 'deal_id' => $deal->id]);
        $byPo    = $this->invoice(7_444_447, ['nama_perusahaan' => 'CV Tanpa Nama ' . Str::random(4), 'po_number' => 'PO-88123']);

        $results = $this->match([
            $this->row('in', 7_333_337, 'TRSF E-BANKING CR 0311/FTSCY/WS95051 7333337.00 ' . strtoupper($deal->nama_perusahaan)),
            $this->row('in', 7_444_447, 'TRSF E-BANKING CR 0311/FTSCY/WS95051 7444447.00 PEMBAYARAN PO88123'),
        ]);

        $this->assertSame(['sure', 'sure'], array_column($results, 'status'));
        $this->assertSame($byDeal->id, $results[0]['candidates'][$results[0]['pick']]['targets'][0]['id']);
        $this->assertSame($byPo->id, $results[1]['candidates'][$results[1]['pick']]['targets'][0]['id']);
    }

    public function test_ppn_wapu_dan_selisih_biaya_transfer(): void
    {
        $user = $this->user('Finance');
        // DPP 20.000.000 + PPN 11% = 22.200.000. BUMN memungut PPN dan memotong PPh 23: masuk 19.600.000.
        $wapu = $this->invoice(22_200_000, ['subtotal' => 20_000_000, 'total_vat' => 2_200_000, 'total_discount' => 0]);
        $fee  = $this->invoice(3_456_789);

        $results = $this->match([
            $this->row('in', 19_600_000, 'TRSF E-BANKING CR ' . strtoupper($this->client)),
            $this->row('in', 3_450_289, 'BI-FAST CR BIF TRANSFER DR 008 ' . strtoupper($this->client)),
        ]);

        $wapuTarget = collect($results[0]['candidates'])->firstWhere(fn ($candidate) => $candidate['targets'][0]['id'] === $wapu->id)['targets'][0];
        $this->assertSame([2_600_000.0, 'PPN (WAPU) + PPh 23'], [$wapuTarget['withholding'], $wapuTarget['withholding_label']]);

        $feeCandidate = collect($results[1]['candidates'])->firstWhere(fn ($candidate) => $candidate['targets'][0]['id'] === $fee->id);
        $this->assertSame([6_500.0, 'biaya transfer'], [$feeCandidate['targets'][0]['withholding'], $feeCandidate['targets'][0]['withholding_label']]);

        app(MutationRecorder::class)->record($this->account, $user, [['row' => $this->row('in', 19_600_000, 'X'), 'targets' => [$wapuTarget]]], 'wapu');
        $this->assertSame('paid', $wapu->fresh()->status);
        $this->assertStringContainsString('PPN (WAPU) + PPh 23', (string) $wapu->invoiceLogs()->latest('id')->value('log'));
    }

    public function test_proforma_ikut_dicari_lalu_dijadikan_invoice_dan_lunas(): void
    {
        $user     = $this->user('Finance');
        $proforma = $this->invoice(8_765_431, ['type' => 'estimate', 'uuid' => '#PI/0132611/' . random_int(80000, 89999), 'status' => 'draft']);
        $piNumber = $proforma->uuid;
        $row      = $this->row('in', 8_765_431, 'TRSF E-BANKING CR ' . strtoupper($this->client));

        $result = $this->match([$row])[0];
        $this->assertSame('sure', $result['status']);
        $this->assertStringStartsWith('Proforma #PI/', $result['candidates'][$result['pick']]['label']);
        $this->assertTrue($result['candidates'][$result['pick']]['targets'][0]['convert']);

        $outcome = app(MutationRecorder::class)->record($this->account, $user, [['row' => $row, 'targets' => $result['candidates'][$result['pick']]['targets']]], 'pi');
        $this->assertSame([], $outcome['failed']);
        $this->assertSame($piNumber, $outcome['recorded'][0]['targets'][0]['converted_from']);

        $proforma->refresh();
        $this->assertSame(['sale', 'paid', $piNumber], [$proforma->type, $proforma->status, $proforma->proforma_uuid]);
        $this->assertStringStartsWith('#SC/', $proforma->uuid);
    }

    public function test_cari_manual_invoice_untuk_mutasi_tanpa_pasangan_lalu_catat(): void
    {
        $this->user('Finance');
        $invoice = $this->invoice(15_460_000);

        // Sebagian tanpa nama: aturan tidak menemukan pasangan.
        $this->sendDocument($this->klikBca([['03/11', 'SETORAN TUNAI', 7_000_000, 'CR']], opening: 0));
        $this->assertStringContainsString('Tanpa pasangan di ERP (1)', $this->lastText());
        $this->assertButton('mut:revnone');

        $this->send($this->tap('mut:revnone'));
        $this->assertStringContainsString('Belum ada kandidat', $this->lastText());
        $this->assertButton('mut:find:0');

        $this->send($this->tap('mut:find:0'));
        $this->send($this->text(Str::lower(explode(' ', $this->client)[1])));
        $this->assertStringContainsString($invoice->uuid, $this->lastText());
        $this->assertButton("mut:use:0:i:{$invoice->id}");

        $this->send($this->tap("mut:use:0:i:{$invoice->id}"));
        $this->send($this->tap('mut:sum'));
        $this->assertStringContainsString('Siap dicatat (1)', $this->lastText());

        $this->send($this->tap('mut:ok'));
        $invoice->refresh();
        $this->assertSame('partial', $invoice->status);
        $this->assertEquals(7_000_000, $invoice->paid);
    }

    public function test_mutasi_tanpa_pasangan_diberi_petunjuk_invoice_yang_sudah_lunas(): void
    {
        $paid = $this->invoice(4_321_987, ['status' => 'paid', 'paid' => 4_321_987]);

        $result = $this->match([$this->row('in', 4_321_987, 'TRSF E-BANKING CR ' . strtoupper($this->client))])[0];

        $this->assertSame('none', $result['status']);
        $this->assertStringContainsString("Mungkin sudah dicatat: {$paid->uuid}", $result['note']);
    }

    public function test_mutasi_yang_sama_tidak_dicatat_dua_kali_dan_gagal_satu_tidak_menahan_lain(): void
    {
        $user    = $this->user('Finance');
        $invoice = $this->invoice(5_555_557);
        $paid    = $this->invoice(4_444_447, ['status' => 'paid', 'paid' => 4_444_447]);
        $row     = $this->row('in', 5_555_557, 'TRSF CR ' . $this->client);
        $items   = [
            ['row' => $row, 'targets' => [['type' => 'invoice', 'id' => $invoice->id, 'amount' => 5_555_557]]],
            ['row' => $this->row('in', 4_444_447, 'TRSF CR LAIN'), 'targets' => [['type' => 'invoice', 'id' => $paid->id, 'amount' => 4_444_447]]],
        ];

        $first = app(MutationRecorder::class)->record($this->account, $user, $items, 'a');
        $this->assertCount(1, $first['recorded']);
        $this->assertStringContainsString('sudah lunas', $first['failed'][0]['reason']);

        $second = app(MutationRecorder::class)->record($this->account, $user, [$items[0]], 'b');
        $this->assertSame([], $second['recorded']);
        $this->assertSame('Mutasi ini sudah pernah dicatat.', $second['failed'][0]['reason']);
        $this->assertSame(1, Transaction::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->count());

        // Mutasi yang sudah dicatat dikenali saat dicocokkan ulang.
        $this->assertSame('duplicate', $this->match([$row])[0]['status']);
    }

    // =================================================================
    // Bot
    // =================================================================

    public function test_finance_mengunggah_csv_lalu_mencatat_dengan_satu_tombol(): void
    {
        $this->user('Finance');
        $budi    = $this->employee('Budiman', 'Santosa');
        $invoice = $this->invoice(15_437_219);
        $expense = $this->expense($budi, 487_313);

        $this->sendDocument($this->klikBca([
            ['03/11', 'TRSF E-BANKING CR 0311/FTSCY/WS95051 ' . strtoupper($this->client), 15_437_219, 'CR'],
            ['04/11', 'TRSF E-BANKING DB 0411/FTFVA/WS95031 BUDIMAN SANTOSA', 487_313, 'DB'],
            ['05/11', 'BIAYA ADM', 10_000, 'DB'],
            ['06/11', 'TRSF E-BANKING CR 0611/FTSCY/WS95051 PENGIRIM TIDAK DIKENAL', 1_919_191, 'CR'],
        ], opening: 1_000_000));

        $text = $this->lastText();
        $this->assertStringContainsString('✅ Saldo cocok', $text);
        $this->assertStringContainsString('✅ <b>Siap dicatat (2)</b>', $text);
        $this->assertStringContainsString($invoice->uuid, $text);
        $this->assertStringContainsString("Expense #{$expense->id}", $text);
        $this->assertStringContainsString('❓ <b>Tanpa pasangan di ERP (1)</b>', $text);
        $this->assertStringContainsString('🏦 biaya/bunga bank 1', $text);
        $this->assertButton('mut:ok');
        $this->assertSame('unpaid', $invoice->fresh()->status, 'Belum ada yang berubah sebelum Catat.');

        $this->send($this->tap('mut:ok'));

        $this->assertStringContainsString('✅ <b>2 mutasi dicatat</b>', $this->lastText());
        $this->assertStringContainsString('1 invoice dibayar', $this->lastText());
        $this->assertStringContainsString('1 expense dibayarkan', $this->lastText());
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('Dibayarkan', $expense->fresh()->status);

        // Tombol yang ditekan lagi tidak mencatat dua kali.
        $this->send($this->tap('mut:ok'));
        $this->assertStringContainsString('sudah tidak berlaku', $this->lastText());
        $this->assertSame(1, Transaction::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->count());
    }

    public function test_mutasi_yang_ragu_ditinjau_dan_dipilih(): void
    {
        $this->user('Finance');
        $invoice = $this->invoice(15_450_000);

        $this->sendDocument($this->klikBca([
            ['03/11', 'SETORAN TUNAI', 15_450_000, 'CR'],
        ], opening: 0));

        $this->assertStringContainsString('🟡 <b>Perlu dipilih (1)</b>', $this->lastText());
        $this->assertButton('mut:rev');

        $this->send($this->tap('mut:rev'));
        $this->assertStringContainsString('Tinjau 1 dari 1', $this->lastText());
        $this->assertStringContainsString($invoice->uuid, $this->lastText());
        $this->assertStringContainsString('nama/nomor tidak ada di berita transfer', $this->lastText());

        $index = 0;
        $this->send($this->tap("mut:pick:0:{$index}"));
        $this->assertStringContainsString('✅ <b>Siap dicatat (1)</b>', $this->lastText());
        $this->assertStringContainsString('(dipilih)', $this->lastText());

        $this->send($this->tap('mut:ok'));
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_rekening_ditanyakan_bila_nomornya_tidak_dikenal(): void
    {
        $this->user('Finance');
        $invoice = $this->invoice(15_437_227);
        $csv     = str_replace($this->accountNumber, '5550001112', $this->klikBca([
            ['03/11', 'TRSF E-BANKING CR ' . strtoupper($this->client), 15_437_227, 'CR'],
        ], opening: 0));

        $this->sendDocument($csv);

        $this->assertStringContainsString('Mutasi ini untuk rekening yang mana?', $this->lastText());
        $this->assertStringContainsString('5550001112', $this->lastText());

        $this->send($this->tap("mut:acc:{$this->account->id}"));
        $this->assertStringContainsString('Nomor rekening di mutasi (5550001112) berbeda', $this->lastText());
        $this->assertStringContainsString('✅ <b>Siap dicatat (1)</b>', $this->lastText());
    }

    public function test_unggahan_ulang_tidak_mencatat_lagi(): void
    {
        $this->user('Finance');
        $invoice = $this->invoice(15_437_229);
        $csv     = $this->klikBca([['03/11', 'TRSF E-BANKING CR ' . strtoupper($this->client), 15_437_229, 'CR']], opening: 0);

        $this->sendDocument($csv);
        $this->send($this->tap('mut:ok'));
        $this->assertSame('paid', $invoice->fresh()->status);

        $this->sendDocument($csv);
        $this->assertStringContainsString('♻️ sudah dicatat dari unggahan sebelumnya 1', $this->lastText());
        $this->assertStringContainsString('Siap dicatat (0)', $this->lastText());
        $this->assertStringNotContainsString('mut:ok', json_encode($this->lastRequest()?->data()['reply_markup'] ?? []));
    }

    public function test_tombol_ringkasan_unggahan_lama_tidak_mencatat_unggahan_baru(): void
    {
        $this->user('Finance');
        $oktober  = $this->invoice(15_437_233);
        $november = $this->invoice(15_437_237);

        $this->sendDocument($this->klikBca([['03/10', 'TRSF E-BANKING CR ' . strtoupper($this->client), 15_437_233, 'CR']], opening: 0));
        $ringkasanOktober = 10 + $this->updateId;
        $this->sendDocument($this->klikBca([['03/11', 'TRSF E-BANKING CR ' . strtoupper($this->client), 15_437_237, 'CR']], opening: 0));

        $this->send($this->tap('mut:ok', $ringkasanOktober));
        $this->assertStringContainsString('sudah tidak berlaku', $this->lastText());
        $this->assertSame(['unpaid', 'unpaid'], [$oktober->fresh()->status, $november->fresh()->status]);

        $this->send($this->tap('mut:ok'));
        $this->assertSame('paid', $november->fresh()->status);
    }

    public function test_file_album_yang_selesai_dibaca_belakangan_dilewati(): void
    {
        $user     = $this->user('Finance');
        $oktober  = $this->invoice(15_437_233);
        $november = $this->invoice(15_437_237);

        // Album dua foto: foto kedua (November) selesai dibaca lebih dulu, foto pertama menyusul.
        $this->sendDocument($this->klikBca([['03/11', 'TRSF E-BANKING CR ' . strtoupper($this->client), 15_437_237, 'CR']], opening: 0));
        app(\App\Services\Telegram\BankStatementFlow::class)->process(
            $this->chatId,
            $this->klikBca([['03/10', 'TRSF E-BANKING CR ' . strtoupper($this->client), 15_437_233, 'CR']], opening: 0),
            'oktober.csv',
            $user,
            since: 1,
        );
        $this->assertStringContainsString('oktober.csv dilewati', strip_tags($this->lastText()));

        // Ringkasan yang aktif tetap milik November.
        $this->send($this->tap('mut:ok'));
        $this->assertSame(['unpaid', 'paid'], [$oktober->fresh()->status, $november->fresh()->status]);
    }

    public function test_album_screenshot_digabung_jadi_satu_mutasi(): void
    {
        IntegrationSettings::fake([
            'gemini_api_key'          => 'kunci-tes',
            'gemini_model'            => 'gemini-3.5-flash-lite',
            'telegram_bot_token'      => '111:PENGAJUAN',
            'telegram_webhook_secret' => 'rahasia-bot-pengajuan',
            'finance_bot_token'       => '222:FINANCE',
            'finance_webhook_secret'  => self::SECRET,
        ]);
        $user    = $this->user('Finance');
        $invoice = $this->invoice(15_437_233);
        $this->gemini = [
            'bank' => 'BCA', 'account_number' => $this->accountNumber, 'period_start' => null, 'period_end' => null,
            'opening_balance' => null, 'closing_balance' => null,
            'rows' => [['date' => today()->toDateString(), 'description' => 'TRSF E-BANKING CR ' . strtoupper($this->client), 'amount' => 15_437_233, 'direction' => 'in', 'balance' => null]],
        ];
        // PNG 1×1: dua screenshot di album yang sama.
        $this->csv = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');

        $flow = app(\App\Services\Telegram\BankStatementFlow::class);
        foreach ([501, 502] as $id) {
            $flow->receive($this->chatId, [
                'message_id'     => $id,
                'media_group_id' => 'album-mutasi',
                'chat'           => ['id' => $this->chatId, 'type' => 'private'],
                'photo'          => [['file_id' => "p{$id}", 'file_unique_id' => "u{$id}", 'file_size' => strlen($this->csv)]],
            ], $user);
        }
        app()->terminate();

        // Satu panggilan baca gambar membawa kedua screenshot (panggilan lain: pemeriksa AI).
        $reads = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $request) => str_contains($request->url(), 'generativelanguage') && str_contains(json_encode($request->data()), 'inlineData'))
            ->values();
        $this->assertCount(1, $reads);
        $this->assertCount(2, collect($reads[0]->data()['contents'][0]['parts'])->filter(fn ($part) => isset($part['inlineData'])));

        $this->send($this->tap('mut:ok', 600));
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_alasan_tolak_tidak_terbaca_sebagai_pencarian_mutasi(): void
    {
        $this->user('Finance');
        $this->sendDocument($this->klikBca([['03/11', 'TRSF E-BANKING CR TANPA PASANGAN', 777_000, 'CR']], opening: 0));
        $this->send($this->tap('mut:find:0')); // menunggu kata kunci invoice

        // Notifikasi expense baru masuk, Finance menolak dan menulis alasannya.
        $expense = Expense::create(['user_id' => User::value('id'), 'submission_date' => today(), 'category' => 'Transport', 'keterangan_expense' => 'Grab', 'amount' => 50_000, 'paid' => 0, 'status' => 'Pending']);
        $this->send($this->tap("apv:no:expense:{$expense->id}"));
        $this->send($this->text('Nota tidak lengkap'));

        $this->assertSame('Nota tidak lengkap', $expense->fresh()->rejection_reason);
    }

    public function test_karyawan_tidak_bisa_mengunggah_mutasi(): void
    {
        $this->user(null);
        $invoice = $this->invoice(15_437_231);

        $this->sendDocument($this->klikBca([['03/11', 'TRSF E-BANKING CR ' . strtoupper($this->client), 15_437_231, 'CR']], opening: 0));

        $this->assertStringNotContainsString('Siap dicatat', $this->lastText());
        $this->assertSame('unpaid', $invoice->fresh()->status);
        $this->assertSame(0, BankMutation::where('payment_account_id', $this->account->id)->count());
    }

    public function test_perintah_mutasi_menjelaskan_cara_pakai(): void
    {
        $this->user('Finance');

        $this->send($this->text('/mutasi'));

        $this->assertStringContainsString('Catat pembayaran dari mutasi rekening', $this->lastText());
        $this->assertStringContainsString('CSV / Excel', $this->lastText());
    }

    // =================================================================
    // Unggah dari ERP (Mutasi Rekening → Unggah mutasi)
    // =================================================================

    public function test_finance_mengunggah_mutasi_dari_erp_lalu_mencatat(): void
    {
        $finance = $this->user('Finance');
        $budi    = $this->employee('Budiman', 'Santosa');
        $invoice = $this->invoice(15_437_219);
        $expense = $this->expense($budi, 487_313);
        $advance = $this->advance($budi, 2_345_671);
        // Dibayar dari tombol ERP tanggal 7; uangnya keluar tanggal 5.
        app(\App\Services\Payout::class)->advance($advance, 2_345_671, $this->account, $finance, [], \Illuminate\Support\Carbon::parse('2026-11-07'));
        $this->actingAs($finance);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

        $csv  = $this->klikBca([
            ['03/11', 'TRSF E-BANKING CR 0311/FTSCY/WS95051 ' . strtoupper($this->client), 15_437_219, 'CR'],
            ['04/11', 'TRSF E-BANKING DB 0411/FTFVA/WS95031 BUDIMAN SANTOSA', 487_313, 'DB'],
            ['05/11', 'TRSF E-BANKING DB 0511/FTFVA/WS95031 BUDIMAN SANTOSA', 2_345_671, 'DB'],
            ['06/11', 'TRSF E-BANKING CR 0611/FTSCY/WS95051 PENGIRIM TIDAK DIKENAL', 1_919_191, 'CR'],
        ], opening: 5_000_000);
        $page = \Livewire\Livewire::test(\App\Filament\Resources\BankMutationResource\Pages\UploadMutations::class)
            ->set('data.files', [\Illuminate\Http\UploadedFile::fake()->createWithContent('mutasi.csv', $csv)])
            ->call('read')
            ->assertHasNoErrors()
            ->assertSee(['Pasti', 'Sudah tercatat', 'Tanpa pasangan', $invoice->uuid])
            ->assertSee('Catat 3 mutasi');

        $this->assertSame($this->account->id, $page->get('accountId'), 'Rekening dikenali dari nomornya.');
        $this->assertSame(['sure', 'sure', 'recorded', 'none'], array_column($page->get('results'), 'status'));
        $this->assertSame('unpaid', $invoice->fresh()->status, 'Belum ada yang berubah sebelum Catat.');

        // Mutasi keluar yang belum dicatat tersimpan walau sudah ada pasangannya.
        $waiting = \App\Models\UnprovenPayment::where('payment_account_id', $this->account->id);
        $this->assertSame(2, (clone $waiting)->where('note', 'like', 'Ada pasangan:%')->count());

        // Hasil baca dikunci; pilihan untuk baris tanpa pasangan diabaikan.
        $page->set('picks.3', '0')->call('record')->assertSee('3 mutasi dicatat');

        $this->assertSame(0, $waiting->count());
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('Dibayarkan', $expense->fresh()->status);
        $this->assertSame('2026-11-05', $advance->fresh()->paid_at->toDateString());
        $this->assertSame(3, BankMutation::where('payment_account_id', $this->account->id)->count());
        $this->assertSame(['duplicate', 'duplicate', 'duplicate', 'none'], array_column($page->get('results'), 'status'), 'Dicocokkan ulang setelah dicatat.');

        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $page->set('results', []);
    }

    public function test_pembayaran_tanpa_bukti_tersimpan_lalu_dicocokkan_ke_nota_atau_ditandai_beres(): void
    {
        $finance = $this->user('Finance');
        $suffix  = Str::upper(Str::random(4));
        $this->actingAs($finance);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

        $csv = $this->klikBca([
            ['03/11', "TRSF E-BANKING DB 0311/FTFVA/WS95031 PLAT GALVANIS WARSONO{$suffix}", 427_313, 'DB'],
            ['04/11', "TRSF E-BANKING DB 0411/FTFVA/WS95031 PINDAH DANA{$suffix}", 9_100_313, 'DB'],
        ], opening: 20_000_000);
        \Livewire\Livewire::test(\App\Filament\Resources\BankMutationResource\Pages\UploadMutations::class)
            ->set('data.files', [\Illuminate\Http\UploadedFile::fake()->createWithContent('mutasi.csv', $csv)])
            ->call('read')
            ->assertHasNoErrors();

        $pending = \App\Models\UnprovenPayment::where('payment_account_id', $this->account->id)->orderBy('mutation_date')->get();
        $this->assertSame([427_313.0, 9_100_313.0], $pending->map(fn ($p) => (float) $p->amount)->all(), 'Uang keluar tanpa pasangan tersimpan.');
        [$vendor, $move] = $pending->all();

        // Notanya baru diunggah di advance; Cocokkan menemukan dan mengaitkannya.
        $project = \App\Models\Project::create(['nama_project' => "Galeri Zamrud{$suffix}", 'nama_perusahaan' => "PT Uji{$suffix}", 'status' => 'in_progress']);
        $advance = Advance::create([
            'user_id' => $finance->id, 'project_id' => $project->id, 'submission_date' => '2026-10-20', 'category' => 'Project Support',
            'keterangan_advance' => 'Produksi signage', 'amount' => 5_000_000, 'paid' => 5_000_000, 'status' => Advance::STATUS_DIBAYARKAN, 'paid_at' => '2026-10-21',
        ]);
        app(\App\Services\RealisasiService::class)->createBatch($advance, ['uploaded_by' => $finance->id], [
            ['name' => "Plat galvanis Warsono{$suffix}", 'quantity' => 1, 'price' => 427_313, 'receipt_date' => '2026-11-02'],
        ]);

        $list = \Livewire\Livewire::test(\App\Filament\Resources\UnprovenPaymentResource\Pages\ListUnprovenPayments::class)
            ->assertCanSeeTableRecords([$vendor, $move])
            ->callAction('rematch');
        $this->assertStringStartsWith('Ada pasangan: ', $vendor->fresh()->note);

        $list->callTableAction('match', $vendor, data: ['pick' => '0'])->assertHasNoTableActionErrors();

        $this->assertNull($vendor->fresh(), 'Hilang dari daftar setelah dicatat.');
        $mutation = BankMutation::where('payment_account_id', $this->account->id)->sole();
        $this->assertSame(['nota', $advance->id], [$mutation->targets[0]['type'], $mutation->targets[0]['advance_id']]);

        \Livewire\Livewire::test(\App\Filament\Resources\UnprovenPaymentResource\Pages\ListUnprovenPayments::class)->mountTableAction('match', $move)->assertSee('Belum ada pasangan')->assertDontSee('Catat</span>', false);

        // Yang memang tanpa nota ditandai beres dan tidak tampil di daftar Belum beres.
        $list->callTableAction('resolve', $move, data: ['resolved_note' => 'Pindah ke rekening tabungan'])
            ->assertCanNotSeeTableRecords([$move]);
        $this->assertSame([$finance->id, 'Pindah ke rekening tabungan'], [$move->fresh()->resolved_by, $move->fresh()->resolved_note]);

        // Unggahan ulang tidak membuka lagi yang sudah beres.
        \App\Models\UnprovenPayment::remember($this->account, [$move->row()], [['status' => 'none', 'note' => 'baru']]);
        $this->assertNotNull($move->fresh()->resolved_at);
    }

    public function test_tanpa_izin_catat_mutasi_tidak_bisa_membuka_unggah_mutasi(): void
    {
        $this->actingAs($this->user('Staff'));
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));

        \Livewire\Livewire::test(\App\Filament\Resources\BankMutationResource\Pages\UploadMutations::class)->assertForbidden();
        \Livewire\Livewire::test(\App\Filament\Resources\UnprovenPaymentResource\Pages\ListUnprovenPayments::class)->assertForbidden();
    }

    // =================================================================
    // Helper
    // =================================================================

    /**
     * CSV seperti unduhan mutasi KlikBCA.
     *
     * @param  array<int, array{0: string, 1: string, 2: int, 3: string}>  $rows
     */
    private function klikBca(array $rows, float $opening, ?float $closing = null): string
    {
        $balance = $opening;
        $lines   = [
            "No. rekening : {$this->accountNumber}",
            'Nama : PT DIGITALK KREATIF',
            'Periode : 01/11/2026 - 07/11/2026',
            'Kode Mata Uang : IDR',
            '',
            'Tanggal Transaksi,Keterangan,Cabang,Jumlah,,Saldo',
        ];

        foreach ($rows as [$date, $description, $amount, $flag]) {
            $balance += $flag === 'CR' ? $amount : -$amount;
            $lines[]  = "'{$date},\"{$description}\",'0000',\"" . number_format($amount, 2, '.', ',') . "\",{$flag},\"" . number_format($balance, 2, '.', ',') . '"';
        }

        $lines[] = '';
        $lines[] = 'Saldo Awal,"' . number_format($opening, 2, '.', ',') . '"';
        $lines[] = 'Saldo Akhir,"' . number_format($closing ?? $balance, 2, '.', ',') . '"';

        return implode("\n", $lines) . "\n";
    }

    private function read(string $data, string $name = 'mutasi.csv'): array
    {
        $result = app(StatementReader::class)->read($data, $name);
        $this->assertArrayHasKey('statement', $result, $result['error'] ?? '');

        return $result['statement'];
    }

    // =================================================================
    // KlikBCA Bisnis (CorpAcct): berita dan nama pengirim terpisah
    // =================================================================

    public function test_corpacct_klikbca_bisnis_dibaca_dengan_ringkasan_mutasi(): void
    {
        $csv = $this->corpAcct([
            ['04/11/2026', 'TRSF E-BANKING CR 0411/FTSCY/WS95051 6650000.00  DP Logo PI/ 0991611/00002  CAKRAWALA RINTIS B ', 6_650_000, 'CR'],
            ['05/11/2026', 'BIAYA ADM', 10_000, 'DB'],
        ], opening: 1_000_000, credit: [6_650_000, 1], debit: [10_000, 1]);

        $statement = app(StatementReader::class)->read($csv, 'CorpAcctTrxn.csv')['statement'];

        $this->assertSame(['BCA', $this->accountNumber, 'PT CONTOH TES INDONESIA'], [$statement['bank'], $statement['account_number'], $statement['holder']]);
        $this->assertSame(['status' => 'ok', 'difference' => 0, 'method' => 'total & jumlah mutasi'], $statement['check']);

        $bca = \App\Services\BankStatement\BcaDescription::parse($statement['rows'][0]['description']);
        $this->assertSame('DP LOGO PI/ 0991611/00002', $bca['remark'], 'Nomor proforma di berita tidak boleh ikut terbuang.');
        $this->assertSame(['CAKRAWALA RINTIS B', 'dp', 6_650_000.0], [$bca['sender'], $bca['purpose'], $bca['echo']]);

        // Baris yang hilang ketahuan dari jumlah transaksi di ringkasan bank.
        $short = app(StatementReader::class)->read($this->corpAcct([
            ['04/11/2026', 'TRSF E-BANKING CR 0411/FTSCY/WS95051 6650000.00  DP Logo  CAKRAWALA RINTIS B ', 6_650_000, 'CR'],
        ], opening: 0, credit: [7_000_000, 2]), 'CorpAcctTrxn.csv')['statement'];

        $this->assertSame('mismatch', $short['check']['status']);
        $this->assertStringContainsString('kredit terbaca 1 dari 2 transaksi', $short['check']['difference']);
    }

    public function test_corpacct_nomor_proforma_isi_invoice_dp_dan_transfer_dipecah(): void
    {
        $this->user('Finance');
        $tag = Str::upper(Str::random(5));

        // Proforma yang sudah jadi invoice: klien masih menulis nomor proformanya.
        $codeA     = '09' . random_int(10_000, 99_999);
        $converted = $this->invoice(13_300_000, ['nama_perusahaan' => "PT Arunika {$tag}", 'proforma_uuid' => "PI/{$codeA}/00002"]);
        $this->item($converted, 'Logo Kopiku Mon');

        // Tanpa nomor dan nama: dikenali dari isi item.
        $byItems = $this->invoice(10_370_000, ['nama_perusahaan' => "PT Pelita {$tag}"]);
        $this->item($byItems, 'Logo Kopiku Grandmall Sukamaju');

        // Rp 29.017.000 ditransfer dua kali dengan referensi yang sama.
        $split = $this->invoice(29_017_000, ['nama_perusahaan' => "CV Lintang {$tag} Perkasa"]);
        $this->item($split, 'Signage Akrilik Qwert Tower');

        // Proforma dengan nomor berspasi dan item salah ketik di berita.
        $codeD    = '09' . random_int(10_000, 99_999);
        $proforma = $this->invoice(6_611_000, ['type' => 'estimate', 'uuid' => "PI/{$codeD}/00006", 'nama_perusahaan' => "PT Rumah {$tag}"]);
        $this->item($proforma, 'Frame Signage Akrilik');

        $reference = 'BTR261104100' . random_int(100_000, 999_999);
        $sender    = Str::substr("LINTANG {$tag} PERKASA", 0, 18);

        $this->sendDocument($this->corpAcct([
            ['04/11/2026', 'TRSF E-BANKING CR 0411/FTSCY/WS95051 756000.00  pengembalian dana MAJU TERUS SENTOSA  ', 756_000, 'CR'],
            ['04/11/2026', "TRSF E-BANKING CR 0411/ATSCY/WS95321 {$reference}  TL QWERT SIGNAGE AKRILIK  {$sender} ", 20_004_000, 'CR'],
            ['04/11/2026', "TRSF E-BANKING CR 0411/ATSCY/WS95321 {$reference}  TL QWERT SIGNAGE AKRILIK  {$sender} ", 9_013_000, 'CR'],
            ['04/11/2026', "TRSF E-BANKING CR 0411/FTSCY/WS95051 6650000.00  DP Logo Kopiku mon PI/{$codeA}/00002  CAKRAWALA RINTIS B ", 6_650_000, 'CR'],
            ['04/11/2026', 'TRSF E-BANKING CR 0411/FTSCY/WS95051 5185000.00  DP logo kopiku grandmall sukamaju  CAKRAWALA RINTIS B ', 5_185_000, 'CR'],
            ['05/11/2026', "TRSF E-BANKING CR 0511/FTSCY/WS95321 BCA2611050000" . random_int(10_000, 99_999) . "  F-FRAME SIGNANGE PI/ {$codeD}/00006  KARYA MUDA SEJATI ", 6_611_000, 'CR'],
            ['06/11/2026', 'TRSF E-BANKING CR 0611/FTSCY/WS95051 72000.00  Salah TF MAJU LASER JAYA CV  ', 72_000, 'CR'],
        ], opening: 1_000_000, credit: [48_291_000, 7]));

        $text = $this->lastText();
        $this->assertStringContainsString('a.n. PT CONTOH TES INDONESIA', $text);
        $this->assertStringContainsString('✅ Cocok dengan ringkasan bank', $text);
        $this->assertStringContainsString('✅ <b>Siap dicatat (5)</b>', $text);
        $this->assertStringContainsString('↩️ <b>Bukan pembayaran tagihan (2)</b>', $text);
        $this->assertStringContainsString('Pengembalian dana dari MAJU TERUS SENTOSA', $text);
        $this->assertStringContainsString('Salah transfer dari MAJU LASER JAYA CV', $text);

        // Mutasi → invoice per blok, dipisah baris kosong; sisa tagihan berjalan untuk transfer yang dipecah.
        $this->assertStringContainsString("\n\n<b>1) 4 Nov 2026 ⬇️ Rp 20.004.000</b>\n👤 Dari <b>{$sender}</b>\n💬 TL QWERT SIGNAGE AKRILIK\n➡️ <b>Invoice {$split->uuid}</b>", $text);
        $this->assertStringContainsString('✍️ Masuk <b>Rp 20.004.000</b> → sisa jadi Rp 9.013.000', $text);
        $this->assertStringContainsString('✍️ Masuk <b>Rp 9.013.000</b> → <b>LUNAS</b>', $text);
        $this->assertStringContainsString('↑ rincian sama dengan mutasi sebelumnya', $text);
        $this->assertStringContainsString('✍️ Masuk <b>Rp 6.650.000</b> → sisa jadi Rp 6.650.000', $text);

        // Semua yang siap dicatat, per halaman menurut panjang pesan.
        $this->send($this->tap('mut:ready:0'));
        $ready = $this->lastText();
        $this->send($this->tap('mut:ready:1'));
        $ready .= $this->lastText();
        $this->assertStringContainsString('📋 <b>Siap dicatat (5)</b>', $ready);
        $this->assertStringContainsString("➡️ <b>Proforma PI/{$codeD}/00006</b>", $ready);
        $this->assertStringContainsString('→ <b>LUNAS</b> · proforma dijadikan invoice dulu', $ready);
        $this->send($this->tap('mut:sum'));

        $state   = Cache::get("telegram:finance-mutasi:{$this->chatId}");
        $results = $state['results'];
        $target  = fn (int $row) => $results[$row]['candidates'][$results[$row]['pick']];

        $this->assertSame([$split->id, $split->id], [$target(1)['targets'][0]['id'], $target(2)['targets'][0]['id']]);
        $this->assertStringContainsString('transfer dipecah 2x', implode(' ', $target(1)['reasons']));
        $this->assertSame($converted->id, $target(3)['targets'][0]['id']);
        $this->assertStringContainsString("nomor proforma PI/{$codeA}/00002", implode(' ', $target(3)['reasons']));
        $this->assertSame($byItems->id, $target(4)['targets'][0]['id']);
        $this->assertStringContainsString('GRANDMALL', implode(' ', $target(4)['reasons']));
        $this->assertSame([$proforma->id, true], [$target(5)['targets'][0]['id'], $target(5)['targets'][0]['convert'] ?? false]);
        $this->assertStringContainsString('SIGNANGE', implode(' ', $target(5)['reasons']), 'Salah ketik satu huruf tetap cocok dengan item.');

        $this->send($this->tap('mut:ok'));

        $done = $this->lastText();
        $this->assertStringContainsString('✅ <b>5 mutasi dicatat</b>', $done);
        $this->assertStringContainsString(': masuk Rp 20.004.000 → sisa Rp 9.013.000', $done, 'Sisa sesudah mutasi itu, bukan sesudah semuanya.');
        $this->assertStringContainsString("\n\n<b>2) 4 Nov 2026 ⬇️ Rp 9.013.000</b>\n➡️ Invoice <b>{$split->uuid}</b>", $done);
        $this->assertStringContainsString(': masuk Rp 9.013.000 → <b>LUNAS</b>', $done);
        $this->assertStringContainsString("(dari proforma PI/{$codeD}/00006)", $done);
        $this->assertStringContainsString(': masuk Rp 6.650.000 → sisa Rp 6.650.000', $done);
        $this->assertSame('paid', $split->fresh()->status, 'Dua transfer yang dipecah melunasi satu invoice.');
        $this->assertEquals(6_650_000, $converted->fresh()->paid);
        $this->assertEquals(5_185_000, $byItems->fresh()->paid);
        $this->assertSame(['sale', 'paid'], [$proforma->fresh()->type, $proforma->fresh()->status]);
    }

    public function test_ringkasan_panjang_tetap_dalam_batas_telegram_dan_sisanya_per_halaman(): void
    {
        $this->user('Finance');
        $rows = [];

        foreach (range(1, 14) as $n) {
            $amount = 7_000_000 + $n * 101_017;
            $this->invoice($amount)->invoicesItems()->create(['item' => "Paket kampanye bulan ke-{$n} dengan materi lengkap", 'qty' => 1, 'price' => $amount, 'total' => $amount]);
            $rows[] = [sprintf('%02d/11', 1 + $n % 6), 'TRSF E-BANKING CR 0311/FTSCY/WS95051 ' . strtoupper($this->client), $amount, 'CR'];
        }

        $this->sendDocument($this->klikBca($rows, opening: 0));

        $units = fn (string $html) => intdiv(strlen(mb_convert_encoding(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-16LE', 'UTF-8')), 2);
        $text  = $this->lastText();

        $this->assertStringContainsString('✅ <b>Siap dicatat (14)</b>', $text);
        $this->assertLessThanOrEqual(4096, $units($text));
        $this->assertMatchesRegularExpression('/…dan \d+ lainnya: tekan <b>📋 Lihat semua yang siap dicatat<\/b>/', $text);
        $this->assertButton('mut:ready:0');

        $this->send($this->tap('mut:ready:0'));
        $this->assertStringContainsString('📋 <b>Siap dicatat (14)</b> · halaman 1 dari ', $this->lastText());
        $this->assertLessThanOrEqual(4096, $units($this->lastText()));
        $this->assertButton('mut:ready:1');
        $this->assertButton('mut:ok');
    }

    public function test_pengirim_yang_pasti_di_satu_baris_membantu_baris_lain(): void
    {
        $tag     = Str::upper(Str::random(5));
        $code    = '09' . random_int(10_000, 99_999);
        $first   = $this->invoice(4_123_000, ['nama_perusahaan' => "CV Senja {$tag}", 'uuid' => "#TES/{$code}/00031"]);
        $second  = $this->invoice(3_317_000, ['nama_perusahaan' => "CV Senja {$tag}"]);
        $sender  = 'HARTONO ' . Str::upper(Str::random(6));

        $results = $this->match([
            $this->row('in', 4_123_000, "TRSF E-BANKING CR 0411/FTSCY/WS95051 4123000.00 · INV {$code}/00031 · {$sender}"),
            $this->row('in', 3_317_000, "TRSF E-BANKING CR 0511/FTSCY/WS95051 3317000.00 · PEMBAYARAN KEDUA · {$sender}", '2026-11-05'),
        ]);

        $this->assertSame('sure', $results[0]['status']);
        $this->assertSame('sure', $results[1]['status'], 'Pengirim yang sama baru saja membayar klien ini di baris pertama.');
        $this->assertSame($second->id, $results[1]['candidates'][$results[1]['pick']]['targets'][0]['id']);
        $this->assertContains('✓ pengirim yang sama membayar invoice klien ini di baris lain file ini', $results[1]['candidates'][$results[1]['pick']]['reasons']);
        $this->assertNotNull($first);
    }

    private function match(array $rows): array
    {
        return app(MutationMatcher::class)->match($rows, $this->account);
    }

    private function row(string $direction, float $amount, string $description, string $date = '2026-11-03'): array
    {
        return ['key' => hash('sha256', Str::random(20)), 'date' => $date, 'description' => $description, 'amount' => (float) $amount, 'direction' => $direction, 'balance' => null];
    }

    /**
     * Ekspor KlikBCA Bisnis (CorpAcctTrxn): kolom Jumlah berakhiran CR/DB,
     * tanpa saldo per baris, ringkasan "Mutasi Kredit : total","jumlah" di bawah.
     */
    private function corpAcct(array $rows, float $opening, ?array $credit = null, ?array $debit = null): string
    {
        $lines = [
            '"Informasi Rekening - Mutasi Rekening"," "," "," "," ",',
            '',
            "\"No. rekening : {$this->accountNumber}\"",
            '"Nama : PT CONTOH TES INDONESIA"',
            '"Periode : 01/11/2026 - 09/11/2026"',
            '"Kode Mata Uang : Rp"',
            '"Tanggal Transaksi","Keterangan","Cabang","Jumlah"',
        ];

        foreach ($rows as [$date, $description, $amount, $flag]) {
            $lines[] = "\"{$date}\",\"{$description}\",\"0000\",\"" . number_format($amount, 2, '.', ',') . " {$flag}\"";
        }

        $lines[] = '"Saldo Awal : ' . number_format($opening, 2, '.', ',') . '"';

        if ($credit) {
            $lines[] = '"Mutasi Kredit : ' . number_format($credit[0], 2, '.', ',') . "\",\"{$credit[1]}\"";
        }

        if ($debit) {
            $lines[] = '"Mutasi Debet : ' . number_format($debit[0], 2, '.', ',') . "\",\"{$debit[1]}\"";
        }

        return implode("\n", $lines) . "\n";
    }

    private function item(Invoice $invoice, string $name): void
    {
        \App\Models\InvoicesItem::create(['invoice_id' => $invoice->id, 'item' => $name, 'qty' => 1, 'price' => $invoice->grand_total, 'total' => $invoice->grand_total]);
    }

    private function invoice(float $total, array $attributes = []): Invoice
    {
        return Invoice::create($attributes + [
            'uuid'            => '#TES/' . Str::upper(Str::random(8)),
            'user_id'         => User::value('id'),
            'type'            => 'sale',
            'type_payment'    => 'full_payment',
            'status'          => 'unpaid',
            'nama_perusahaan' => $this->client,
            'date'            => '2026-10-20',
            'due_date'        => '2026-11-20',
            'subtotal'        => $total,
            'total_discount'  => 0,
            'total_vat'       => 0,
            'grand_total'     => $total,
            'paid'            => 0,
        ]);
    }

    private function expense(User $owner, float $amount): Expense
    {
        return Expense::create(['user_id' => $owner->id, 'submission_date' => '2026-11-01', 'category' => 'Transport', 'keterangan_expense' => 'Grab ke klien', 'amount' => $amount, 'paid' => 0, 'status' => 'Disetujui']);
    }

    private function advance(User $owner, float $amount): Advance
    {
        return Advance::create(['user_id' => $owner->id, 'submission_date' => '2026-11-01', 'category' => 'Project Support', 'keterangan_advance' => 'Sewa alat shooting', 'amount' => $amount, 'status' => 'Disetujui']);
    }

    private function employee(string $firstname, string $lastname): User
    {
        return User::forceCreate([
            'username'     => 'emp_' . Str::lower(Str::random(8)),
            'firstname'    => $firstname,
            'lastname'     => $lastname,
            'email'        => Str::lower(Str::random(10)) . '@example.test',
            'password'     => bcrypt('rahasia'),
            'is_active'    => true,
            'push_enabled' => false,
        ]);
    }

    private function user(?string $role): User
    {
        $user = User::forceCreate([
            'username'           => 'mut_' . Str::lower(Str::random(8)),
            'firstname'          => 'Tes',
            'lastname'           => $role ?? 'Karyawan',
            'email'              => Str::lower(Str::random(10)) . '@example.test',
            'password'           => bcrypt('rahasia'),
            'is_active'          => true,
            'push_enabled'       => false,
            'telegram_chat_id'   => (string) $this->chatId,
            'telegram_linked_at' => now(),
        ]);

        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    private function fakeTelegram(): void
    {
        Http::fake(function (Request $request) {
            return match (true) {
                str_contains($request->url(), '/getFile')                    => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/mutasi.csv', 'file_size' => strlen($this->csv)]]),
                str_contains($request->url(), 'api.telegram.org/file/')       => Http::response($this->csv),
                str_contains($request->url(), 'generativelanguage.googleapis') => $this->gemini
                    ? Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->gemini)]]]]]])
                    : Http::response(['error' => ['message' => 'tidak dipakai']], 500),
                default                                                       => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
            };
        });
    }

    private function sendDocument(string $csv): void
    {
        $this->csv = $csv;

        $this->send([
            'update_id' => 820_000_000 + ++$this->updateId,
            'message'   => [
                'message_id' => 10 + $this->updateId,
                'chat'       => ['id' => $this->chatId, 'type' => 'private'],
                'from'       => ['id' => $this->chatId, 'is_bot' => false, 'first_name' => 'Tes'],
                'document'   => ['file_id' => 'f' . $this->updateId, 'file_unique_id' => 'u' . $this->updateId, 'file_name' => 'mutasi.csv', 'mime_type' => 'text/csv', 'file_size' => strlen($csv)],
            ],
        ]);
    }

    private function send(array $update): void
    {
        $this->postJson('/api/telegram/finance-webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertOk();
    }

    private function text(string $text): array
    {
        return [
            'update_id' => 820_000_000 + ++$this->updateId,
            'message'   => [
                'message_id' => 10 + $this->updateId,
                'chat'       => ['id' => $this->chatId, 'type' => 'private'],
                'from'       => ['id' => $this->chatId, 'is_bot' => false, 'first_name' => 'Tes'],
                'text'       => $text,
            ],
        ];
    }

    /**
     * @param  int|null  $messageId  pesan yang tombolnya ditekan; default pesan bot terbaru (setelah file terakhir)
     */
    private function tap(string $data, ?int $messageId = null): array
    {
        return [
            'update_id'      => 820_000_000 + ++$this->updateId,
            'callback_query' => [
                'id'      => 'cb-' . $this->updateId,
                'data'    => $data,
                'message' => ['message_id' => $messageId ?? 10 + $this->updateId, 'chat' => ['id' => $this->chatId, 'type' => 'private']],
            ],
        ];
    }

    private function lastRequest(): ?Request
    {
        return collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $request) => preg_match('#/(sendMessage|editMessageText)$#', $request->url()))
            ->last();
    }

    private function lastText(): string
    {
        return (string) $this->lastRequest()?->data()['text'];
    }

    private function assertButton(string $callbackData): void
    {
        $this->assertStringContainsString(
            '"callback_data":"' . $callbackData . '"',
            json_encode($this->lastRequest()?->data()['reply_markup'] ?? []),
            "Tombol {$callbackData} tidak ada."
        );
    }
}
