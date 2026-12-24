<?php

namespace Tests\Feature;

use App\Exceptions\InvoicePaymentException;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\BankMutation;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BankStatement\MutationRecorder;
use App\Services\InvoicePayment;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pembayaran invoice yang salah catat bisa dibatalkan: transaksi rekening
 * hilang, saldo kembali, tagihan terbuka lagi, dan alasannya tercatat.
 */
class InvoicePaymentCancelTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private PaymentAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->user    = $this->user('super_admin');
        $this->account = PaymentAccount::create([
            'name' => 'Rekening Tes ' . Str::upper(Str::random(4)), 'bank_name' => 'BCA',
            'account_number' => (string) random_int(1_000_000_000, 9_999_999_999), 'account_holder' => 'Tes',
            'initial_balance' => 1_000_000, 'is_active' => true,
        ]);
        $this->actingAs($this->user);
    }

    public function test_pembayaran_dibatalkan_lewat_tombol_dan_tagihan_terbuka_lagi(): void
    {
        $invoice = $this->invoice(10_000_000);
        $pay     = app(InvoicePayment::class);
        $pay->pay($invoice, 4_000_000, $this->account, $this->user);
        $pay->pay($invoice, 6_000_000, $this->account, $this->user);
        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);

        $wrong = Transaction::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->where('amount', 6_000_000)->sole();
        $this->assertArrayHasKey('payment:' . $wrong->id, InvoicePayment::cancellable($invoice));

        Livewire::test(ListInvoices::class)
            ->assertTableActionVisible('cancelPayment', $invoice)
            ->callTableAction('cancelPayment', $invoice, data: ['entry' => 'payment:' . $wrong->id, 'reason' => 'Salah pilih invoice'])
            ->assertHasNoTableActionErrors();

        $invoice->refresh();
        $this->assertSame(['partial', 4_000_000.0], [$invoice->status, (float) $invoice->paid]);
        $this->assertModelMissing($wrong);
        $this->assertEquals(1_000_000 + 4_000_000, $this->account->fresh()->current_balance);
        $this->assertSame([4_000_000.0], $invoice->invoiceMetas()->where('key', 'payments')->pluck('value')->map(fn ($v) => (float) $v)->all());
        $this->assertStringContainsString('Alasan: Salah pilih invoice', $invoice->invoiceLogs()->latest('id')->value('log'));

        // Pembayaran terakhir ikut dibatalkan: kembali menunggu, bisa dibayar lagi.
        $first = Transaction::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->sole();
        $pay->cancel($invoice, $first->id, $this->user, 'Nominal salah');
        $this->assertSame(['pending', 0.0], [$invoice->fresh()->status, (float) $invoice->fresh()->paid]);
        $this->assertTrue(InvoicePayment::isPayable($invoice->fresh()));
        $this->assertEquals(1_000_000, $this->account->fresh()->current_balance);
    }

    public function test_transaksi_invoice_lain_tidak_bisa_dibatalkan_dari_sini(): void
    {
        $invoice = $this->invoice(5_000_000);
        $other   = $this->invoice(5_000_000);
        app(InvoicePayment::class)->pay($other, 5_000_000, $this->account, $this->user);
        $foreign = Transaction::where('reference_type', 'invoice')->where('reference_id', $other->id)->sole();

        $this->expectException(InvoicePaymentException::class);

        try {
            app(InvoicePayment::class)->cancel($invoice, $foreign->id, $this->user, 'Coba');
        } finally {
            $this->assertModelExists($foreign);
            $this->assertEquals(5_000_000, $other->fresh()->paid);
        }
    }

    public function test_pembayaran_dari_mutasi_dilepas_beserta_potongan_pph(): void
    {
        $invoice = $this->invoice(11_100_000);
        $row     = ['key' => hash('sha256', Str::random(20)), 'date' => '2026-11-03', 'description' => 'TRSF CR TES', 'amount' => 10_900_000.0, 'direction' => 'in', 'balance' => null];

        app(MutationRecorder::class)->record($this->account, $this->user, [['row' => $row, 'targets' => [
            ['type' => 'invoice', 'id' => $invoice->id, 'amount' => 10_900_000.0, 'withholding' => 200_000.0, 'withholding_label' => 'PPh 23'],
        ]]], 'tes-batal');
        $this->assertSame('paid', $invoice->fresh()->status);

        $payment = Transaction::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->sole();
        $this->assertStringContainsString('(dari mutasi)', InvoicePayment::cancellable($invoice)['payment:' . $payment->id]);

        app(InvoicePayment::class)->cancel($invoice, $payment->id, $this->user, 'Salah klien');

        $invoice->refresh();
        $this->assertSame(['pending', 0.0], [$invoice->status, (float) $invoice->paid]);
        $this->assertFalse($invoice->invoiceMetas()->where('key', 'withholding')->exists(), 'Potongan dari mutasi yang sama ikut batal.');
        $this->assertFalse(BankMutation::where('fingerprint', $row['key'])->exists(), 'Baris mutasi bisa dicatat ulang.');

        // Dicatat ulang dari /mutasi: tidak ditolak sebagai "sudah pernah dicatat".
        $again = app(MutationRecorder::class)->record($this->account, $this->user, [['row' => $row, 'targets' => [
            ['type' => 'invoice', 'id' => $invoice->id, 'amount' => 10_900_000.0],
        ]]], 'tes-ulang');
        $this->assertSame([], $again['failed']);
    }

    public function test_potongan_pajak_bisa_dibatalkan_sendiri(): void
    {
        $invoice = $this->invoice(10_000_000);
        app(InvoicePayment::class)->pay($invoice, 9_800_000, $this->account, $this->user);
        app(InvoicePayment::class)->withhold($invoice, 200_000, $this->user);
        $meta = $invoice->invoiceMetas()->where('key', 'withholding')->sole();
        $invoice->refresh();

        Livewire::test(ListInvoices::class)
            ->callTableAction('cancelPayment', $invoice, data: ['entry' => 'withholding:' . $meta->id, 'reason' => 'Klien tidak memotong']);

        $invoice->refresh();
        $this->assertSame(['partial', 9_800_000.0], [$invoice->status, (float) $invoice->paid]);
        $this->assertEquals(1_000_000 + 9_800_000, $this->account->fresh()->current_balance, 'Uang yang masuk tetap.');
    }

    public function test_riwayat_pembayaran_menunjukkan_tiap_bayar_total_dan_sisa(): void
    {
        $invoice = $this->invoice(10_000_000);
        // Invoice lama: 1 jt tercatat dibayar tanpa transaksi rekening.
        $invoice->update(['paid' => 1_000_000, 'status' => 'partial']);
        $pay = app(InvoicePayment::class);
        $pay->pay($invoice, 4_000_000, $this->account, $this->user);
        $pay->pay($invoice, 2_000_000, $this->account, $this->user, source: \App\Services\Telegram\InvoicePaymentFlow::SOURCE);
        $pay->withhold($invoice, 200_000, $this->user);
        $pay->pay($invoice, 1_000_000, $this->account, $this->user);
        $wrong = Transaction::where('reference_type', 'invoice')->where('reference_id', $invoice->id)->where('amount', 1_000_000)->sole();
        $pay->cancel($invoice, $wrong->id, $this->user, 'Salah nominal');

        $history = InvoicePayment::history($invoice->fresh());

        $this->assertSame([
            [1_000_000.0, 1_000_000.0, 9_000_000.0],
            [4_000_000.0, 5_000_000.0, 5_000_000.0],
            [2_000_000.0, 7_000_000.0, 3_000_000.0],
            [200_000.0, 7_200_000.0, 2_800_000.0],
        ], array_map(fn ($r) => [$r['amount'], $r['paid_after'], $r['remaining_after']], $history['rows']));
        $this->assertSame('Tercatat dibayar tanpa transaksi rekening', $history['rows'][0]['what']);
        $this->assertStringContainsString('lewat bot Telegram', $history['rows'][2]['detail']);
        $this->assertSame([10_000_000.0, 7_200_000.0, 2_800_000.0], [$history['due'], $history['paid'], $history['remaining']]);
        $this->assertCount(1, $history['cancelled']);
        $this->assertStringContainsString('Alasan: Salah nominal', $history['cancelled'][0]['log']);

        Livewire::test(\App\Filament\Resources\InvoiceResource\Pages\ViewInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertSee('Riwayat pembayaran')
            ->assertSee('Tercatat dibayar tanpa transaksi rekening')
            ->assertSee('Salah nominal');
    }

    public function test_tanpa_izin_ubah_invoice_tidak_bisa_membatalkan(): void
    {
        $invoice = $this->invoice(3_000_000);
        app(InvoicePayment::class)->pay($invoice, 3_000_000, $this->account, $this->user);

        $role = Role::create(['name' => 'tes_lihat_invoice_' . Str::random(6), 'guard_name' => 'web']);
        $role->givePermissionTo('view_any_invoice');
        $viewer = $this->user($role->name);
        $this->actingAs($viewer);
        $invoice->refresh();

        Livewire::test(ListInvoices::class)->assertTableActionHidden('cancelPayment', $invoice);
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    // =================================================================

    private function invoice(float $total): Invoice
    {
        return Invoice::create([
            'uuid'            => '#TES/' . Str::upper(Str::random(8)),
            'user_id'         => $this->user->id,
            'type'            => 'sale',
            'type_payment'    => 'full_payment',
            'status'          => 'pending',
            'nama_perusahaan' => 'PT Batal Bayar Tes',
            'date'            => today(),
            'due_date'        => today()->addDays(14),
            'subtotal'        => $total,
            'total'           => $total,
            'grand_total'     => $total,
            'paid'            => 0,
        ]);
    }

    private function user(string $role): User
    {
        $user = User::forceCreate([
            'username'     => 'batal_' . Str::lower(Str::random(8)),
            'firstname'    => 'Tes',
            'lastname'     => $role,
            'email'        => Str::lower(Str::random(10)) . '@example.test',
            'password'     => bcrypt('rahasia'),
            'is_active'    => true,
            'push_enabled' => false,
        ]);

        $user->assignRole($role);

        return $user;
    }
}
