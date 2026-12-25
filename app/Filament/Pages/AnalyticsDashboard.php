<?php

namespace App\Filament\Pages;

use App\Models\Advance;
use App\Models\Asset;
use App\Models\Deal;
use App\Models\Expense;
use App\Models\Leads;
use App\Models\PaymentAccount;
use App\Models\Project;
use App\Models\Quotation;
use App\Models\RealisasiItem;
use App\Models\Task;
use App\Models\Transaction;
use App\Helpers\Money;
use App\Services\AdvanceProjection;
use App\Services\FinanceOverview;
use App\Services\MoneyFlow;
use App\Services\ReportPeriod;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use App\Models\Invoice;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;

class AnalyticsDashboard extends Page
{
    use HasPageShield, WithPagination;

    protected static ?string $navigationIcon = 'heroicon-o-presentation-chart-line';
    protected static ?string $navigationLabel = 'Financial Analytics';
    protected static ?string $title = 'Analytics';
    protected static ?int $navigationSort = 5;

    public static function getNavigationLabel(): string
    {
        return \App\Helpers\NavigationHelper::getLabel('analytics', 'Financial Analytics');
    }

    public static function getNavigationGroup(): ?string
    {
        return __("Finance");
    }

    protected static string $view = 'filament.pages.analytics-dashboard';

    #[Url]
    public ?string $activeTab = 'overview';

    /** Advance yang dipilih di tab Advance & Expense; kosong = semua. */
    #[Url(as: 'advance')]
    public ?string $advanceId = null;

    // Bulan (Y-m) yang rinciannya dibuka di tabel Cocokkan per bulan.
    public ?string $reconMonth = null;

    // Date Filter
    public ?string $dateFrom = null;
    public ?string $dateTo = null;
    public string $dateRange = 'this_month';

    // ============================================
    // BOOT & MOUNT
    // ============================================

    public function mount(): void
    {
        // Tab Advances dan Analisis Advance sudah digabung ke laporan Advance & Expense.
        if (in_array($this->activeTab, ['advances', 'advance_analysis'], true)) {
            $this->activeTab = 'expenses';
        }

        $this->setDateRange($this->dateRange);
    }

    public function setDateRange(string $range): void
    {
        $this->dateRange = $range;
        $this->firstPages();
        $now = Carbon::now();

        switch ($range) {
            case 'today':
                $this->dateFrom = $now->copy()->startOfDay()->toDateString();
                $this->dateTo = $now->copy()->endOfDay()->toDateString();
                break;
            case 'this_week':
                $this->dateFrom = $now->copy()->startOfWeek()->toDateString();
                $this->dateTo = $now->copy()->endOfWeek()->toDateString();
                break;
            case 'this_month':
                $this->dateFrom = $now->copy()->startOfMonth()->toDateString();
                $this->dateTo = $now->copy()->endOfMonth()->toDateString();
                break;
            case 'last_month':
                $this->dateFrom = $now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
                $this->dateTo = $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString();
                break;
            case 'this_quarter':
                $this->dateFrom = $now->copy()->startOfQuarter()->toDateString();
                $this->dateTo = $now->copy()->endOfQuarter()->toDateString();
                break;
            case 'this_year':
                $this->dateFrom = $now->copy()->startOfYear()->toDateString();
                $this->dateTo = $now->copy()->endOfYear()->toDateString();
                break;
            case 'custom':
                // Keep existing values
                break;
        }
    }

    /** Tanggal diketik sendiri: tombol periode tidak lagi menyala, dan tabel kembali ke halaman 1. */
    public function updated(string $property): void
    {
        if (in_array($property, ['dateFrom', 'dateTo'], true)) {
            $this->dateRange = 'custom';
            $this->firstPages();
        }
    }

    private function firstPages(): void
    {
        foreach (['transactions_page', 'assets_page', 'projects_page'] as $page) {
            $this->resetPage($page);
        }
    }

    /** Periode yang dipakai semua tab. Tanggal yang dikosongkan = awal / akhir bulan ini. */
    public function period(): ReportPeriod
    {
        $date = function (?string $value, Carbon $default): Carbon {
            try {
                return filled($value) ? Carbon::parse($value) : $default;
            } catch (\Throwable) {
                return $default;
            }
        };

        return ReportPeriod::between($date($this->dateFrom, now()->startOfMonth()), $date($this->dateTo, now()->endOfMonth()));
    }

    // ============================================
    // OVERVIEW DATA
    // ============================================

    public function getOverviewData(): array
    {
        $period = $this->period();
        $unpaid = $this->unpaid($this->invoices());
        $in     = MoneyFlow::inLines($period);
        $out    = MoneyFlow::outLines($period);

        $totalLeads     = Leads::count();
        $convertedLeads = Leads::where('is_converted', true)->count();
        $overrun        = app(FinanceOverview::class)->openAdvances()
            ->filter(fn (array $row) => $row['overrun'] > 0 && ! $row['advance']->overrunCleared());
        $unproven       = \App\Models\UnprovenPayment::unresolved();

        return [
            'period' => $period->label(),

            'leads' => [
                'total' => $totalLeads,
                'period' => $period->apply(Leads::query(), 'created_at')->count(),
                'converted' => $convertedLeads,
                'conversion_rate' => $totalLeads > 0 ? round($convertedLeads / $totalLeads * 100, 1) : 0,
            ],

            'deals' => [
                'active' => Deal::whereNotIn('status', ['Selesai', 'Hold', 'Kalah'])->count(),
                'period' => $period->apply(Deal::query(), 'created_at')->count(),
            ],

            // Pendapatan = uang yang diterima dari invoice, menurut tanggal bayar (termasuk bayar sebagian).
            'revenue' => [
                'all_time' => $this->received(ReportPeriod::all()),
                'period' => $this->received($period),
                'pending' => (float) $unpaid->sum(fn (Invoice $invoice) => FinanceOverview::invoiceUnpaid($invoice)),
                'pending_count' => $unpaid->count(),
            ],

            // Sama dengan tab Advance & Expense: masuk menurut tanggal bayar, keluar menurut tanggal struk.
            'money' => [
                'in' => (float) $in->sum('amount'),
                'in_other' => (float) $in->where('client', false)->sum('amount'),
                'out' => (float) $out->sum('amount'),
                'expense' => (float) $out->where('type', 'expense')->sum('amount'),
                'advance' => (float) $out->where('type', 'advance')->sum('amount'),
            ],

            'expenses' => [
                // Nota expense semua waktu, tanpa yang ditolak (sama dengan uang keluar).
                'all_time' => Expense::where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'Ditolak'))->sum('amount'),
                'pending' => Expense::where('status', 'Pending')->sum('amount'),
                'pending_count' => Expense::where('status', 'Pending')->count(),
            ],

            'advances' => [
                // Nota realisasi advance semua waktu, bukan uang advance yang dicairkan.
                'all_time' => (float) RealisasiItem::whereHas('realizasi.advance', fn ($query) => $query->where('status', '!=', Advance::STATUS_DITOLAK))->sum('subtotal'),
                'pending' => Advance::where('status', 'Pending')->sum('amount'),
                'pending_count' => Advance::where('status', 'Pending')->count(),
                // Nota di atas plafon yang belum disetujui.
                'overrun' => (float) $overrun->sum('overrun'),
                'overrun_count' => $overrun->count(),
                'recent' => $period->apply(Advance::with('user'), 'submission_date')
                    ->orderByDesc('submission_date')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get(),
            ],

            // Uang keluar di mutasi bank yang belum ada notanya.
            'unproven' => ['count' => (clone $unproven)->count(), 'amount' => (float) $unproven->sum('amount')],

            'accounts' => $this->accounts(),
        ];
    }

    /** Rekening aktif dan Kas Kecil dengan saldonya sekarang. */
    private function accounts(): \Illuminate\Support\Collection
    {
        return PaymentAccount::active()->orderBy('name')->get()
            ->each(fn (PaymentAccount $account) => $account->available_balance = $account->getAvailableBalance());
    }

    // ============================================
    // REVENUE DATA
    // ============================================

    public function getRevenueData(): array
    {
        $period = $this->period();
        $now    = Carbon::now();

        // Pendapatan = uang diterima menurut tanggal bayar; belum dibayar = sisa tagihan
        // (sama dengan ringkasan di daftar invoice). Nilai invoice = yang ditagih.
        $invoices = $this->invoices();
        $sales    = $invoices->where('type', 'sale');
        $proforma = $invoices->where('type', 'estimate')
            ->reject(fn (Invoice $invoice) => in_array(strtolower((string) $invoice->status), FinanceOverview::INVOICE_CANCELLED, true));
        $unpaid   = $this->unpaid($invoices);
        $overdue  = $unpaid->filter(fn (Invoice $invoice) => $invoice->due_date && Carbon::parse($invoice->due_date)->lt($now->copy()->startOfDay()));
        $left     = fn ($group) => (float) $group->sum(fn (Invoice $invoice) => FinanceOverview::invoiceUnpaid($invoice));
        $billed   = app(FinanceOverview::class)->forPeriod($period);

        $stats = (object) [
            'total_revenue'         => $this->received(ReportPeriod::all()),
            'current_month_revenue' => $this->received(ReportPeriod::between($now->copy()->startOfMonth(), $now)),
            'period_revenue'        => $this->received($period),
            'billed'                => $billed->invoiceTotals()['total'],
            'pending_count'         => $unpaid->count(),
            'pending_total'         => $left($unpaid),
            'overdue_count'         => $overdue->count(),
            'overdue_total'         => $left($overdue),
        ];

        // Pembayaran yang diterima pada periode, satu baris per transaksi (log bayar).
        $payments = $period->apply(Transaction::with('paymentAccount'), 'transaction_date')
            ->where('type', Transaction::TYPE_IN)
            ->where('reference_type', Transaction::REFERENCE_INVOICE)
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->limit(20)
            ->get();
        $byId = $invoices->keyBy('id');
        $payments->each(fn (Transaction $payment) => $payment->setRelation('invoice', $byId->get($payment->reference_id)));

        // Semua invoice per status; proforma belum menjadi tagihan, jadi terpisah.
        $distribution = (object) ['proforma' => $this->billed($proforma), 'proforma_count' => $proforma->count()];

        foreach (['paid', 'partial', 'pending', 'cancelled', 'draft'] as $status) {
            $group = $sales->where('status', $status);
            $distribution->{$status} = $this->billed($group);
            $distribution->{"{$status}_count"} = $group->count();
        }

        return [
            'period' => $period->label(),
            'stats' => $stats,
            'payments' => $payments,
            'recent' => $billed->invoiceRows()->take(20),
            'distribution' => $distribution,
        ];
    }

    /**
     * Semua invoice (termasuk proforma, seperti sebelumnya) beserta invoice DP
     * tautannya, untuk menghitung yang ditagih per invoice.
     *
     * @return \Illuminate\Support\Collection<int, Invoice>
     */
    private function invoices(): \Illuminate\Support\Collection
    {
        // Model Invoice tidak memakai SoftDeletes, tapi kolomnya ada.
        return Invoice::with('parentInvoice')->whereNull('deleted_at')->get();
    }

    /**
     * Jumlah nilai invoice = yang ditagih (Invoice::amountDue()): invoice DP sebesar
     * DP-nya, full payment sebesar Total, pelunasan sebesar harga penuh − DP.
     */
    private function billed(\Illuminate\Support\Collection $invoices): float
    {
        return round((float) $invoices->sum(fn (Invoice $invoice) => $invoice->amountDue()), 2);
    }

    /** Uang yang diterima dari invoice pada rentang itu, menurut tanggal bayar. */
    private function received(ReportPeriod $range): float
    {
        return round((float) $range->apply(Transaction::query(), 'transaction_date')
            ->where('type', Transaction::TYPE_IN)
            ->where('reference_type', Transaction::REFERENCE_INVOICE)
            ->sum('amount'), 2);
    }

    /** Invoice penjualan yang masih ada sisa tagihannya (termasuk draft dan bayar sebagian). */
    private function unpaid(\Illuminate\Support\Collection $invoices): \Illuminate\Support\Collection
    {
        return $invoices->filter(fn (Invoice $invoice) => $invoice->type === 'sale'
            && ! in_array(strtolower((string) $invoice->status), FinanceOverview::INVOICE_CANCELLED, true)
            && FinanceOverview::invoiceUnpaid($invoice) > 0);
    }

    // ============================================
    // ADVANCE & EXPENSE (laporan untuk orang awam)
    // ============================================

    /**
     * Uang masuk dan uang keluar pada periode.
     *
     * Uang keluar dihitung dari NOTA yang masuk, menurut tanggal struk: nota
     * expense dan nota realisasi advance (item lama tanpa tanggal struk memakai
     * tanggal batch-nya diunggah). Pencairan uang advance dan status bayar tidak
     * dipakai: advance bisa dibayar sambil jalan. Termasuk yang masih Pending;
     * yang ditolak tidak. Uang masuk = transaksi masuk rekening menurut tanggal
     * bayar (MoneyFlow::inLines()).
     */
    public function getSpendingReport(): array
    {
        $period = $this->period();

        // Per bulan: bulan-bulan periode itu (tahun ini = Jan–Des), minimal 6 dan maksimal 12;
        // bulan tanpa uang masuk maupun keluar tidak ditampilkan.
        $from   = CarbonImmutable::parse($period->from);
        $to     = CarbonImmutable::parse($period->to);
        $months = min(max(($to->year - $from->year) * 12 + $to->month - $from->month + 1, 6), 12);

        $range    = ReportPeriod::between(min($from, $to->startOfMonth()->subMonthsNoOverflow($months - 1)), $to);
        $lines    = MoneyFlow::outLines($range);
        $inLines  = MoneyFlow::inLines($range);
        $bankOut  = MoneyFlow::bankOutLines($range);
        $unproven = $range->apply(\App\Models\UnprovenPayment::unresolved(), 'mutation_date')->get(['mutation_date', 'amount'])
            ->map(fn ($row) => ['date' => $row->mutation_date?->toDateString(), 'amount' => (float) $row->amount]);
        // Saldo Kas Kecil di akhir tiap bulan (semua pemegang), bila sudah ada Kas Kecil.
        $boxes    = PaymentAccount::kasKecil()->get(['id', 'initial_balance']);
        $boxMoves = $boxes->isEmpty() ? collect() : Transaction::whereIn('payment_account_id', $boxes->pluck('id'))
            ->whereDate('transaction_date', '<=', $to->endOfMonth()->toDateString())
            ->get(['type', 'amount', 'transaction_date']);
        $current  = $lines->filter(fn (array $line) => $period->contains($line['date']))->values();
        $expense  = (float) $current->where('type', 'expense')->sum('amount');
        $advance  = (float) $current->where('type', 'advance')->sum('amount');
        $spent    = $expense + $advance;
        $received = $inLines->filter(fn (array $line) => $period->contains($line['date']));
        $moneyIn  = (float) $received->sum('amount');
        $fromClients = (float) $received->where('client', true)->sum('amount');

        $open = app(FinanceOverview::class)->openAdvances()->filter(fn (array $row) => $row['outstanding'] > 0 || $row['overrun'] > 0);

        $categories = $this->shares($current->map(fn (array $line) => ['label' => $line['category'], 'amount' => $line['amount']]), $spent);

        // Per bulan: masuk, keluar rekening vs nota, dan mutasi keluar yang belum ada buktinya.
        $trend = collect(range($months - 1, 0))->map(function (int $back) use ($to, $lines, $inLines, $bankOut, $unproven, $boxes, $boxMoves) {
            $month = $to->startOfMonth()->subMonthsNoOverflow($back);
            $range = ReportPeriod::between($month, $month->endOfMonth());
            $in    = fn ($rows) => $rows->filter(fn (array $row) => $range->contains($row['date']));

            return [
                'key'             => $month->format('Y-m'),
                'label'           => $month->locale('id')->translatedFormat('M Y'),
                'in'              => (float) $in($inLines)->sum('amount'),
                'out'             => (float) $in($lines)->sum('amount'),
                'bank_out'        => (float) $in($bankOut)->sum('amount'),
                'unproven'        => $in($unproven)->count(),
                'unproven_amount' => (float) $in($unproven)->sum('amount'),
                'kas_kecil'       => $boxes->isEmpty() ? null : (float) $boxes->sum('initial_balance') + (float) $boxMoves
                    ->filter(fn (Transaction $move) => $move->transaction_date->lte($month->endOfMonth()))
                    ->sum(fn (Transaction $move) => $move->type === Transaction::TYPE_IN ? (float) $move->amount : -(float) $move->amount),
            ];
        })->filter(fn (array $month) => $month['in'] > 0 || $month['out'] > 0 || $month['bank_out'] > 0 || $month['unproven'] > 0)->values();

        return [
            'petty'    => $this->pettyCash($to, $months, $lines),
            'period'   => $period->label(),
            'cards'    => [
                ['label' => 'Uang masuk', 'value' => $moneyIn, 'tone' => 'success',
                    'note' => $moneyIn - $fromClients > 0
                        ? 'Dari klien ' . Money::short($fromClients) . ' · lainnya ' . Money::short($moneyIn - $fromClients)
                        : 'Dari pembayaran klien'],
                ['label' => 'Uang keluar', 'value' => $spent, 'tone' => 'danger',
                    'note' => 'Expense ' . Money::short($expense) . ' · advance ' . Money::short($advance)],
                ['label' => 'Selisih', 'value' => $moneyIn - $spent, 'tone' => $moneyIn - $spent < 0 ? 'danger' : 'success', 'signed' => true,
                    'note' => 'Masuk − keluar'],
            ],
            'trend'      => $trend,
            'recon'      => $this->reconDetail($trend, $lines, $bankOut, $open),
            'categories' => $categories,
            'projects'   => $this->shares($current->map(fn (array $line) => ['label' => $line['project'], 'amount' => $line['amount']]), $spent),
            'people'     => $this->shares($current->map(fn (array $line) => ['label' => $line['person'], 'amount' => $line['amount']]), $spent),
            'items'      => $current->flatMap(fn (array $line) => $line['items'])
                ->filter(fn (array $item) => trim($item['label']) !== '')
                ->groupBy(fn (array $item) => \Illuminate\Support\Str::of($item['label'])->squish()->lower()->toString())
                ->map(fn ($group) => ['label' => \Illuminate\Support\Str::of($group->first()['label'])->squish()->toString(), 'amount' => (float) $group->sum('amount'), 'count' => $group->count()])
                ->sortByDesc('amount')
                ->take(8)
                ->values(),
            'open'       => $open->sortByDesc(fn (array $row) => $row['outstanding'] + $row['overrun'])->take(8)->values(),
            'open_count' => $open->count(),
        ];
    }

    /**
     * Rincian satu bulan di tabel Cocokkan per bulan: uang keluar rekening per
     * jenis, nota per jenis, dan advance yang dibayar bulan itu beserta yang
     * belum ada notanya sekarang. Null bila tidak ada bulan yang dibuka.
     */
    private function reconDetail(\Illuminate\Support\Collection $trend, \Illuminate\Support\Collection $lines, \Illuminate\Support\Collection $bankOut, \Illuminate\Support\Collection $open): ?array
    {
        $row = $trend->firstWhere('key', $this->reconMonth);

        if (! $row) {
            return null;
        }

        $month = CarbonImmutable::parse($row['key'] . '-01');
        $range = ReportPeriod::between($month, $month->endOfMonth());
        $bank  = $bankOut->filter(fn (array $line) => $range->contains($line['date']));
        $nota  = $lines->filter(fn (array $line) => $range->contains($line['date']));
        $paid  = $bank->whereNotNull('advance_id')->groupBy('advance_id')->map(fn ($group) => (float) $group->sum('amount'));
        $openById = $open->keyBy(fn (array $open) => $open['advance']->id);

        return $row + [
            'title'    => $month->locale('id')->translatedFormat('F Y'),
            'bank'     => $this->shares($bank->map(fn (array $line) => ['label' => $line['label'], 'amount' => $line['amount']]), $row['bank_out']),
            'nota'     => $this->shares($nota->map(fn (array $line) => ['label' => $line['type'] === 'expense' ? 'Nota expense' : 'Nota advance', 'amount' => $line['amount']]), $row['out']),
            'advances' => Advance::with('user', 'project.deal')->whereIn('id', $paid->keys())->get()
                ->map(fn (Advance $advance) => ['advance' => $advance, 'paid' => $paid[$advance->id], 'missing' => (float) ($openById[$advance->id]['outstanding'] ?? 0)])
                ->sortByDesc('missing')->values(),
        ];
    }

    /**
     * Petty cash per bulan: yang ditransfer (mutasi berita PETTY CASH) dibanding
     * yang dipakai, yaitu expense (tanpa gaji/lembur/fee dan yang dibayar
     * langsung dari rekening) ditambah nota advance yang tidak dibayar lewat
     * transfer ke vendor. Kosong bila belum ada petty cash yang dicatat.
     *
     * @param  \Illuminate\Support\Collection<int, array>  $lines  dari MoneyFlow::outLines
     * @return array<int, array{label: string, received: float, expense: float, nota: float, difference: float}>
     */
    private function pettyCash(CarbonImmutable $to, int $months, \Illuminate\Support\Collection $lines): array
    {
        $first    = $to->startOfMonth()->subMonthsNoOverflow($months - 1);
        $received = \App\Models\Transaction::where('type', 'out')->where('category', 'petty_cash')
            ->whereBetween('transaction_date', [$first->toDateString(), $to->endOfMonth()->toDateString()])
            ->get(['amount', 'transaction_date']);

        if ($received->isEmpty()) {
            return [];
        }

        $paidFromBank = \App\Models\Transaction::where('reference_type', 'expense')
            ->whereNotIn('payment_account_id', \App\Models\PaymentAccount::kasKecil()->select('id'))->pluck('reference_id')->flip();
        $linkedNota   = \App\Services\BankStatement\MutationMatcher::linkedNotaIds();
        $used         = $lines->filter(fn (array $line) => $line['type'] === 'expense'
            ? ! in_array($line['category'], \App\Enums\FinanceCategory::payroll(), true) && ! isset($paidFromBank[$line['id']])
            : ! isset($linkedNota[$line['id']]));

        return collect(range($months - 1, 0))->map(function (int $back) use ($to, $received, $used) {
            $month = $to->startOfMonth()->subMonthsNoOverflow($back);
            $range = ReportPeriod::between($month, $month->endOfMonth());
            $in    = (float) $received->filter(fn ($transaction) => $range->contains($transaction->transaction_date->toDateString()))->sum('amount');
            $lines = $used->filter(fn (array $line) => $range->contains($line['date']));
            $exp   = (float) $lines->where('type', 'expense')->sum('amount');
            $nota  = (float) $lines->where('type', 'advance')->sum('amount');

            return ['label' => $month->locale('id')->translatedFormat('M Y'), 'received' => $in, 'expense' => $exp, 'nota' => $nota, 'difference' => $in - $exp - $nota];
        })->filter(fn (array $month) => $month['received'] > 0 || $month['expense'] > 0 || $month['nota'] > 0)->values()->all();
    }

    /**
     * Pilihan laporan per advance, terbaru dulu. Yang ditolak tidak ikut.
     *
     * @return array<int, string>
     */
    public function getAdvanceOptions(): array
    {
        return Advance::with('user', 'project.deal')
            ->where('status', '!=', Advance::STATUS_DITOLAK)
            ->latest('submission_date')
            ->latest('id')
            ->get()
            ->mapWithKeys(fn (Advance $advance) => [$advance->id => implode(' · ', [
                '#' . $advance->id,
                $advance->user?->fullName ?? 'Tanpa nama',
                $advance->projectLabel(),
                Money::short($advance->amount),
                $advance->submission_date?->format('d/m/Y') ?? '-',
            ])])
            ->all();
    }

    /**
     * Satu advance: ringkasan dan semua struk realisasinya, tidak dibatasi
     * periode. Struk lama tanpa tanggal memakai tanggal batch-nya diunggah.
     *
     * @return array{advance: Advance, cards: array, items: \Illuminate\Support\Collection}|null
     */
    public function getAdvanceReport(): ?array
    {
        $advance = $this->advanceId
            ? Advance::with('user', 'project.deal', 'realizasis.items.files')->find((int) $this->advanceId)
            : null;

        if (! $advance) {
            return null;
        }

        $items = $advance->realizasis->flatMap(fn ($batch) => $batch->items->map(fn (RealisasiItem $item) => [
            'date'        => ($item->receipt_date ?? $batch->created_at)?->toDateString(),
            'dated'       => $item->receipt_date !== null,
            'name'        => (string) $item->name,
            'description' => (string) $item->description,
            'qty'         => (float) $item->quantity,
            'price'       => (float) $item->price,
            'amount'      => (float) $item->subtotal,
            'batch'       => $batch->batch_number,
            'files'       => $item->files->map(fn ($file) => ['url' => $file->getUrl(), 'name' => $file->original_name ?: basename($file->filepath)])->all(),
        ]))->sortBy([['date', 'asc'], ['batch', 'asc']])->values();

        $receipts = (float) $items->sum('amount');
        $returned = (float) Transaction::where('reference_type', 'advance_return')->where('reference_id', $advance->id)->sum('amount');
        $rest     = (float) $advance->amount - $receipts - $returned;

        return [
            'advance' => $advance,
            'cards'   => [
                ['label' => 'Diajukan', 'value' => (float) $advance->amount, 'tone' => 'strong', 'note' => $advance->submission_date?->locale('id')->translatedFormat('j M Y') ?? '-'],
                ['label' => 'Sudah ada nota', 'value' => $receipts, 'tone' => 'danger', 'note' => $items->count() . ' struk'],
                $rest >= 0
                    ? ['label' => 'Belum ada nota', 'value' => $rest, 'tone' => 'info', 'note' => $returned > 0 ? 'Setelah dikembalikan ' . Money::short($returned) : 'Diajukan − sudah ada nota']
                    : ['label' => 'Nota lebih dari pengajuan', 'value' => -$rest, 'tone' => 'warning', 'note' => 'Nota melebihi yang diajukan'],
            ],
            'items'   => $items,
        ];
    }

    /**
     * Gabungkan baris berlabel sama, terbesar dulu, dengan porsinya dari $total.
     * Lebih dari 8 baris: sisanya jadi "Lainnya".
     *
     * @param  \Illuminate\Support\Collection<int, array{label: string, amount: float}>  $rows
     * @return \Illuminate\Support\Collection<int, array{label: string, amount: float, share: int}>
     */
    private function shares(\Illuminate\Support\Collection $rows, float $total): \Illuminate\Support\Collection
    {
        $grouped = $rows->groupBy('label')
            ->map(fn ($group, $label) => ['label' => (string) $label, 'amount' => (float) $group->sum('amount')])
            ->filter(fn (array $row) => $row['amount'] > 0)
            ->sortByDesc('amount')
            ->values();

        if ($grouped->count() > 8) {
            $grouped = $grouped->take(7)->push(['label' => 'Lainnya', 'amount' => (float) $grouped->slice(7)->sum('amount')]);
        }

        return $grouped->map(fn (array $row) => $row + ['share' => $total > 0 ? (int) round($row['amount'] / $total * 100) : 0]);
    }

    // ============================================
    // TRANSACTIONS DATA
    // ============================================

    /** Mutasi rekening apa adanya menurut tanggal transaksi (bukan nota). */
    public function getTransactionsData(): array
    {
        $period = $this->period();

        // Pindah uang ke Kas Kecil tidak dihitung masuk/keluar.
        $sum = fn (string $type) => (float) $period->apply(Transaction::query()->external(), 'transaction_date')->where('type', $type)->sum('amount');
        $in  = $sum(Transaction::TYPE_IN);
        $out = $sum(Transaction::TYPE_OUT);

        $transactions = $period->apply(Transaction::with('paymentAccount'), 'transaction_date')
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'transactions_page');

        $moved      = \App\Services\KasKecil::transferSources()->pluck('reference_id')->flip();
        $categories = Transaction::getCategories() + ['petty_cash' => 'Petty cash'];
        $transactions->getCollection()->each(fn (Transaction $transaction) => $transaction->kind = match (true) {
            isset($moved[$transaction->id])                                                                   => 'Pindah ke Kas Kecil',
            $transaction->reference_type === Transaction::REFERENCE_TRANSFER                                  => 'Pindah dari rekening',
            $transaction->reference_type === Transaction::REFERENCE_INVOICE                                   => 'Pembayaran invoice',
            $transaction->reference_type === Transaction::REFERENCE_EXPENSE                                   => 'Expense',
            $transaction->reference_type === Transaction::REFERENCE_ADVANCE                                   => 'Bayar advance',
            $transaction->reference_type === 'advance_return'                                                 => 'Sisa advance kembali',
            $transaction->reference_type === Transaction::REFERENCE_NOTA                                      => 'Nota advance',
            default                                                                                           => $categories[$transaction->category] ?? 'Lainnya',
        });

        $moves = $period->apply(Transaction::query(), 'transaction_date')
            ->selectRaw('payment_account_id, type, SUM(amount) AS total')
            ->groupBy('payment_account_id', 'type')
            ->get();

        return [
            'period' => $period->label(),
            'transactions' => $transactions,
            'accounts' => $this->accounts()->each(function (PaymentAccount $account) use ($moves) {
                $own = $moves->where('payment_account_id', $account->id);
                $account->period_in  = (float) $own->where('type', Transaction::TYPE_IN)->sum('total');
                $account->period_out = (float) $own->where('type', Transaction::TYPE_OUT)->sum('total');
            }),
            'summary' => ['total_in' => $in, 'total_out' => $out, 'net' => $in - $out],
        ];
    }

    // ============================================
    // PIPELINE DATA
    // ============================================

    /**
     * Deal per status dengan nilainya. Nilai deal = harga penuh invoice/proforma-nya
     * (pelunasan menempel ke invoice DP-nya, tidak dihitung dua kali), atau quotation
     * yang tidak ditolak bila belum ada invoice.
     */
    public function getPipelineData(): array
    {
        $period   = $this->period();
        $invoices = $this->invoices()->reject(fn (Invoice $invoice) => in_array(strtolower((string) $invoice->status), FinanceOverview::INVOICE_CANCELLED, true));
        $byDeal   = $invoices->filter(fn (Invoice $invoice) => $invoice->deal_id && ! $invoices->contains('id', $invoice->parent_invoice_id))->groupBy('deal_id');

        // Quotation dari menu Quotation belum tertaut ke deal: dicocokkan lewat perusahaan + PIC.
        $client     = fn ($record) => mb_strtolower(trim($record->nama_perusahaan) . '|' . trim((string) $record->nama_pic));
        $quotations = Quotation::where('status', '!=', 'Rejected')->get();
        $linked     = $quotations->whereNotNull('deal_id')->groupBy('deal_id');
        $unlinked   = $quotations->whereNull('deal_id')->groupBy($client);

        $stages = collect(\App\Enums\DealStatus::options())->map(fn () => ['count' => 0, 'value' => 0.0])->all();

        foreach (Deal::get(['id', 'status', 'nama_perusahaan', 'nama_pic']) as $deal) {
            $stage = isset($stages[$deal->status]) ? $deal->status : 'Lainnya';
            $stages[$stage] ??= ['count' => 0, 'value' => 0.0];
            $stages[$stage]['count']++;
            $stages[$stage]['value'] += isset($byDeal[$deal->id])
                ? (float) $byDeal[$deal->id]->sum('grand_total')
                : (float) ($linked[$deal->id] ?? $unlinked[$client($deal)] ?? collect())->sum('grand_total');
        }

        $open      = array_intersect_key($stages, array_flip(['Negosiasi', 'Menunggu Pembayaran', 'Pending']));
        $waiting   = $quotations->whereIn('status', ['Pending', 'Approved']);
        $proformas = $invoices->where('type', 'estimate')->filter(fn (Invoice $invoice) => FinanceOverview::invoiceUnpaid($invoice) > 0);

        // Uang yang diterima per klien pada periode, terbesar dulu.
        $byId    = $invoices->keyBy('id');
        $clients = $period->apply(Transaction::query(), 'transaction_date')
            ->where('type', Transaction::TYPE_IN)
            ->where('reference_type', Transaction::REFERENCE_INVOICE)
            ->get(['reference_id', 'amount'])
            ->groupBy(fn (Transaction $payment) => $byId->has($payment->reference_id) ? \App\Helpers\ClientLabel::invoice($byId[$payment->reference_id]) : 'Invoice sudah dihapus')
            ->map(fn ($payments) => (float) $payments->sum('amount'))
            ->sortDesc();

        return [
            'period'       => $period->label(),
            'stages'       => $stages,
            'open_count'   => array_sum(array_column($open, 'count')),
            'open_value'   => array_sum(array_column($open, 'value')),
            'waiting'      => ['count' => $waiting->count(), 'value' => (float) $waiting->sum('grand_total')],
            'proforma'     => ['count' => $proformas->count(), 'value' => (float) $proformas->sum(fn (Invoice $invoice) => FinanceOverview::invoiceUnpaid($invoice))],
            'new_deals'    => $period->apply(Deal::query(), 'created_at')->count(),
            'clients'      => Deal::distinct()->count('nama_perusahaan'),
            'paying'       => $clients->count(),
            'avg_client'   => (float) $clients->avg(),
            'top_clients'  => $clients->take(8),
            'quotations'   => $period->apply(Quotation::query(), 'date')->orderByDesc('date')->orderByDesc('id')->limit(15)->get(),
        ];
    }

    // ============================================
    // ASSETS DATA
    // ============================================

    /** Semua aset yang masih dimiliki sekarang; periode hanya untuk "dibeli di periode ini". */
    public function getAssetsData(): array
    {
        $period       = $this->period();
        $depreciation = app(\App\Services\AssetDepreciation::class);
        $owned        = Asset::with('user')->orderByDesc('tanggal_pembelian')->orderByDesc('id')->get()
            ->each(fn (Asset $asset) => $asset->setAttribute('state', $depreciation->at($asset)))
            ->reject(fn (Asset $asset) => $asset->tanggal_dilepas && $asset->tanggal_dilepas->lte(now()))
            ->values();
        $bought       = $owned->filter(fn (Asset $asset) => $period->contains($asset->tanggal_pembelian));

        return [
            'period'       => $period->label(),
            'all'          => $this->pageOf($owned, 'assets_page'),
            'total'        => $owned->count(),
            'total_value'  => (float) $owned->sum('harga_barang'),
            'book'         => (float) $owned->sum(fn (Asset $asset) => $asset->state['book']),
            'without_group' => $owned->filter(fn (Asset $asset) => $asset->state['status'] === 'tanpa_kelompok')->count(),
            'bought'       => ['count' => $bought->count(), 'value' => (float) $bought->sum('harga_barang')],
            'by_condition' => $owned->groupBy(fn (Asset $asset) => $asset->kondisi ?: 'Tanpa keterangan')
                ->map(fn ($group) => ['count' => $group->count(), 'value' => (float) $group->sum('harga_barang')]),
        ];
    }

    // ============================================
    // PROJECTS DATA
    // ============================================

    /**
     * Project yang berjalan pada periode: sudah mulai, dan belum selesai sebelum
     * periode itu (yang terlambat tetap ikut). Statusnya status deal, sama dengan
     * daftar Project; uang masuk dan biayanya dari ProjectProfit (semua waktu).
     */
    public function getProjectsData(): array
    {
        $period = $this->period();
        $today  = now()->toDateString();
        $money  = \App\Services\ProjectProfit::visibleTo(auth()->user()) ? app(\App\Services\ProjectProfit::class)->summaries() : null;

        $rows = Project::with('deal')->get()
            ->map(function (Project $project) use ($money, $today) {
                $done = in_array(strtolower((string) $project->status), ['completed', 'selesai', 'done'], true) || $project->deal?->status === 'Selesai';
                $end  = $project->timeline_selesai ? Carbon::parse($project->timeline_selesai)->toDateString() : null;

                return [
                    'project' => $project,
                    'start'   => Carbon::parse($project->timeline_mulai ?? $project->created_at)->toDateString(),
                    'end'     => $end,
                    'done'    => $done,
                    'late'    => ! $done && $end !== null && $end < $today,
                    'status'  => $done ? 'Selesai' : ($project->deal?->status ?: ($project->status ?: 'Tanpa status')),
                    'money'   => $money[$project->id] ?? null,
                ];
            })
            ->filter(fn (array $row) => $row['start'] <= $period->to->toDateString()
                && (! $row['done'] || ($row['end'] ?? $row['start']) >= $period->from->toDateString()))
            ->sortByDesc('start')
            ->values();

        return [
            'period'    => $period->label(),
            'all'       => $this->pageOf($rows, 'projects_page'),
            'total'     => $rows->count(),
            'active'    => $rows->filter(fn (array $row) => ! $row['done'] && ! in_array($row['status'], ['Hold', 'Kalah'], true))->count(),
            'completed' => $rows->where('done', true)->count(),
            'late'      => $rows->where('late', true)->count(),
            'by_status' => $rows->countBy('status')->sortDesc(),
            'money'     => $money !== null,
        ];
    }

    /** Uang yang masih dibutuhkan advance, per bulan project selesai. Keadaan sekarang, tidak mengikuti periode. */
    public function getProjectionData(): array
    {
        $groups = app(AdvanceProjection::class)->groups();
        $unsure = [AdvanceProjection::LATE, AdvanceProjection::UNDATED];

        return [
            'groups' => $groups,
            'now'    => AdvanceProjection::totals($groups->get(now()->format('Y-m'), collect())),
            'dated'  => AdvanceProjection::totals($groups->except($unsure)->flatten(1)),
            'unsure' => AdvanceProjection::totals($groups->only($unsure)->flatten(1)),
            'all'    => AdvanceProjection::totals($groups->flatten(1)),
        ];
    }

    private function pageOf(\Illuminate\Support\Collection $rows, string $name): \Illuminate\Pagination\LengthAwarePaginator
    {
        $page = min(max((int) $this->getPage($name), 1), max((int) ceil($rows->count() / 10), 1));

        return new \Illuminate\Pagination\LengthAwarePaginator($rows->forPage($page, 10)->values(), $rows->count(), 10, $page, ['pageName' => $name]);
    }
}
