<?php

namespace Tests\Feature;

use App\Exceptions\PaymentDateException;
use App\Filament\Resources\AdvanceResource\Pages\ListAdvances;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Filament\Resources\InvoiceResource;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\Advance;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BankStatement\MutationRecorder;
use App\Services\PaymentDate;
use App\Services\Payout;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Tanggal bayar mengikuti bukti bayar, bukan hari tombol Bayar ditekan:
 * diisi saat membayar, bisa dikoreksi tanpa dibatalkan, dan pembayaran
 * dari mutasi rekening tetap mengikuti tanggal bank.
 */
class PaymentDateTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private PaymentAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-10 09:00:00');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->user    = $this->user('super_admin');
        $this->account = PaymentAccount::create([
            'name' => 'Rekening Tes ' . Str::upper(Str::random(4)), 'bank_name' => 'BCA',
            'account_number' => (string) random_int(1_000_000_000, 9_999_999_999), 'account_holder' => 'Tes',
            'initial_balance' => 50_000_000, 'is_active' => true,
        ]);
        $this->actingAs($this->user);
    }

    public function test_invoice_dibayar_dengan_tanggal_bukti_lalu_dikoreksi(): void
    {
        $invoice = $this->invoice(10_000_000);

        Livewire::test(ListInvoices::class)
            ->mountTableAction('pay', $invoice)
            ->assertTableActionDataSet(['paid_at' => '2026-11-10'])
            ->setTableActionData(['paid_at' => '2026-11-12'])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['paid_at']);

        Livewire::test(ListInvoices::class)
            ->callTableAction('pay', $invoice, data: ['payment_account_id' => $this->account->id, 'amount' => 10_000_000, 'paid_at' => '2026-11-03'])
            ->assertHasNoTableActionErrors();

        $payment = $this->payment($invoice);
        $this->assertSame('2026-11-03', $payment->transaction_date->toDateString());
        $this->assertSame('2026-11-03', $invoice->fresh()->paidDate()->toDateString());

        // Salah tanggal: dikoreksi tanpa membatalkan pembayaran.
        $invoice->refresh();
        Livewire::test(ListInvoices::class)
            ->assertTableActionVisible('changePaymentDate', $invoice)
            ->callTableAction('changePaymentDate', $invoice, data: ['payment' => $payment->id, 'date' => '2026-11-02'])
            ->assertHasNoTableActionErrors()
            ->assertTableColumnFormattedStateSet('paid_date', '2026-11-02', $invoice);

        $invoice->refresh();
        $this->assertSame(['paid', '2026-11-02'], [$invoice->status, $payment->fresh()->transaction_date->toDateString()]);
        $this->assertSame(1, $invoice->payments()->count(), 'Tidak dicatat ulang.');
        $this->assertStringContainsString('diubah dari 03/11/2026 ke 02/11/2026', $invoice->invoiceLogs()->latest('id')->value('log'));

        $this->get(InvoiceResource::getUrl('view', ['record' => $invoice]))->assertOk()->assertSee('Tanggal bayar')->assertSee('2 Nov 2026');
    }

    public function test_expense_dibayar_dengan_tanggal_bukti_lalu_dikoreksi(): void
    {
        Storage::fake('public');
        $expense = Expense::create(['user_id' => $this->user->id, 'submission_date' => '2026-11-01', 'category' => 'Transport', 'keterangan_expense' => 'Grab',
            'amount' => 150_000, 'paid' => 0, 'status' => 'Disetujui', 'attachment' => 'expense/struk.jpg']);

        Livewire::test(ListExpenses::class)
            ->callTableAction('convert_to_pay', $expense, data: [
                'paid_at' => '2026-11-04', 'paid' => 150_000, 'reference' => 'TRF-1', 'payment_account_id' => $this->account->id,
                'attachment_pay' => [UploadedFile::fake()->image('bukti.jpg')],
            ])
            ->assertHasNoTableActionErrors();

        $payment = $this->payment($expense);
        $this->assertSame(['Dibayarkan', '2026-11-04'], [$expense->fresh()->status, $payment->transaction_date->toDateString()]);

        Livewire::test(ListExpenses::class)
            ->callTableAction('changePaymentDate', $expense->fresh(), data: ['payment' => $payment->id, 'date' => '2026-11-05'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('2026-11-05', $payment->fresh()->transaction_date->toDateString());
    }

    public function test_advance_bayar_bertahap_tanggal_pertama_ikut_dikoreksi(): void
    {
        $advance = Advance::create(['user_id' => $this->user->id, 'submission_date' => '2026-11-01', 'category' => 'Produksi', 'keterangan_advance' => 'Shooting',
            'amount' => 1_000_000, 'status' => Advance::STATUS_DISETUJUI]);
        app(Payout::class)->advance($advance, 1_000_000, $this->account, $this->user, [], Carbon::parse('2026-11-06'));
        $payment = $this->payment($advance);

        Livewire::test(ListAdvances::class)
            ->callTableAction('changePaymentDate', $advance->fresh(), data: ['payment' => $payment->id, 'date' => '2026-11-03'])
            ->assertHasNoTableActionErrors();

        $this->assertSame('2026-11-03', $payment->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-11-03', $advance->fresh()->paid_at->toDateString(), 'paid_at = pembayaran pertama.');
    }

    public function test_pembayaran_dari_mutasi_mengikuti_tanggal_bank(): void
    {
        $invoice = $this->invoice(7_000_000);
        app(MutationRecorder::class)->record($this->account, $this->user, [[
            'row'     => ['key' => Str::random(20), 'date' => '2026-11-05', 'description' => 'TRSF CR PT TES', 'amount' => 7_000_000.0, 'direction' => 'in', 'balance' => null],
            'targets' => [['type' => 'invoice', 'id' => $invoice->id, 'amount' => 7_000_000]],
        ]], 'unggahan-tes');

        $this->assertSame([], PaymentDate::options($invoice));
        $this->expectException(PaymentDateException::class);
        app(PaymentDate::class)->change($invoice, $this->payment($invoice)->id, Carbon::parse('2026-11-01'), $this->user);
    }

    public function test_transaksi_lain_dan_tanggal_mendatang_ditolak(): void
    {
        $invoice = $this->invoice(1_000_000);
        $other   = $this->invoice(2_000_000);
        app(\App\Services\InvoicePayment::class)->pay($other, 2_000_000, $this->account, $this->user, Carbon::parse('2026-11-04'));

        try {
            app(PaymentDate::class)->change($invoice, $this->payment($other)->id, Carbon::parse('2026-11-01'), $this->user);
            $this->fail('Transaksi invoice lain tidak boleh diubah dari invoice ini.');
        } catch (PaymentDateException) {
        }

        $this->expectException(PaymentDateException::class);
        app(PaymentDate::class)->change($other, $this->payment($other)->id, Carbon::parse('2026-11-11'), $this->user);
    }

    private function payment(Invoice|Expense|Advance $record): Transaction
    {
        return PaymentDate::payments($record)->sole();
    }

    private function invoice(float $total): Invoice
    {
        return Invoice::create([
            'uuid'            => '#TES/' . Str::upper(Str::random(8)),
            'user_id'         => $this->user->id,
            'type'            => 'sale',
            'type_payment'    => 'full_payment',
            'status'          => 'pending',
            'nama_perusahaan' => 'PT Tanggal Bayar Tes',
            'date'            => '2026-11-01',
            'due_date'        => '2026-11-15',
            'subtotal'        => $total,
            'total'           => $total,
            'grand_total'     => $total,
            'paid'            => 0,
        ]);
    }

    private function user(string $role): User
    {
        $user = User::forceCreate([
            'username'          => 'tgl_' . Str::lower(Str::random(8)),
            'firstname'         => 'Tes',
            'lastname'          => $role,
            'email'             => Str::lower(Str::random(10)) . '@example.test',
            'email_verified_at' => now(),
            'password'          => bcrypt('rahasia'),
            'is_active'         => true,
            'push_enabled'      => false,
        ]);

        $user->assignRole($role);

        return $user;
    }
}
