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

    protected $paginationTheme = 'bootstrap';
    protected $pageName = 'advances_page';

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

    // ============================================
    // OVERVIEW DATA
    // ============================================

    public function getOverviewData(): array
    {
        $startDate = $this->dateFrom ? Carbon::parse($this->dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $endDate = $this->dateTo ? Carbon::parse($this->dateTo)->endOfDay() : Carbon::now()->endOfDay();
        $startOfMonth = Carbon::now()->startOfMonth();
        $startOfYear = Carbon::now()->startOfYear();

        $unpaid = $this->unpaid($this->invoices());

        // Cache leads counts
        $totalLeads = Leads::count();
        $convertedLeads = Leads::where('is_converted', true)->count();

        return [
            // Leads
            'leads' => [
                'total' => $totalLeads,
                'period' => Leads::whereBetween('created_at', [$startDate, $endDate])->count(),
                'converted' => $convertedLeads,
                'conversion_rate' => $totalLeads > 0 ? round($convertedLeads / $totalLeads * 100, 1) : 0,
            ],

            // Deals
            'deals' => [
                'total' => Deal::count(),
                'active' => Deal::whereNotIn('status', ['Selesai', 'Hold', 'Kalah'])->count(),
                'completed' => Deal::where('status', 'Selesai')->count(),
                'period' => Deal::whereBetween('created_at', [$startDate, $endDate])->count(),
            ],

            // Pendapatan = uang yang diterima dari invoice, menurut tanggal bayar (termasuk bayar sebagian).
            'revenue' => [
                'all_time' => $this->received(ReportPeriod::all()),
                'year_to_date' => $this->received(ReportPeriod::between($startOfYear, now())),
                'period' => $this->received(ReportPeriod::between($startDate, $endDate)),
                'pending' => (float) $unpaid->sum(fn (Invoice $invoice) => FinanceOverview::invoiceUnpaid($invoice)),
                'pending_count' => $unpaid->count(),
            ],

            // Expenses
            'expenses' => [
                // Nota expense semua waktu, tanpa yang ditolak (sama dengan uang keluar).
                'all_time' => Expense::where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'Ditolak'))->sum('amount'),
                'pending' => Expense::where('status', 'Pending')->sum('amount'),
                'pending_count' => Expense::where('status', 'Pending')->count(),
            ],

            // Advances
            'advances' => [
                // Nota realisasi advance semua waktu, bukan uang advance yang dicairkan.
                'all_time' => (float) RealisasiItem::whereHas('realizasi.advance', fn ($query) => $query->where('status', '!=', Advance::STATUS_DITOLAK))->sum('subtotal'),
                'pending' => Advance::where('status', 'Pending')->sum('amount'),
                'pending_count' => Advance::where('status', 'Pending')->count(),
                'recent' => Advance::with('user')
                    ->whereBetween('submission_date', [$startDate, $endDate])
                    ->orderBy('submission_date', 'desc')
                    ->limit(10)
                    ->get(),
            ],

            // Balance
            'balance' => [
                'total' => PaymentAccount::active()->get()->sum(fn($a) => $a->getAvailableBalance()),
                'accounts' => PaymentAccount::active()->count(),
                // Sama dengan tab Advance & Expense: masuk menurut tanggal bayar, keluar menurut nota.
                'monthly_in' => (float) MoneyFlow::inLines(ReportPeriod::between($startOfMonth, now()))->sum('amount'),
                'monthly_out' => (float) MoneyFlow::outLines(ReportPeriod::between($startOfMonth, now()))->sum('amount'),
            ],

            // Tasks
            'tasks' => [
                'completed' => Task::where('status', 'done')->whereBetween('selesai_task', [$startOfMonth, now()])->count(),
                'in_progress' => Task::whereIn('status', ['log', 'process', 'review'])->count(),
                'overdue' => Task::whereIn('status', ['log', 'process', 'review'])->where('selesai_task', '<', now())->count(),
            ],

            // Payment Accounts
            'accounts' => PaymentAccount::active()
                ->select('payment_accounts.*')
                ->selectSub(function ($query) {
                    $query->selectRaw('COALESCE(SUM(CASE WHEN type = "in" THEN amount ELSE 0 END), 0)')
                        ->from('transactions')
                        ->whereColumn('payment_account_id', 'payment_accounts.id');
                }, 'total_in')
                ->selectSub(function ($query) {
                    $query->selectRaw('COALESCE(SUM(CASE WHEN type = "out" THEN amount ELSE 0 END), 0)')
                        ->from('transactions')
                        ->whereColumn('payment_account_id', 'payment_accounts.id');
                }, 'total_out')
                ->get()
                ->map(function ($account) {
                    $account->available_balance = $account->getAvailableBalance();
                    return $account;
                }),
        ];
    }

    // ============================================
    // REVENUE DATA
    // ============================================

    public function getRevenueData(): array
    {
        $startDate = $this->dateFrom ? Carbon::parse($this->dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $endDate = $this->dateTo ? Carbon::parse($this->dateTo)->endOfDay() : Carbon::now()->endOfDay();
        $now = Carbon::now();

        // Pendapatan = uang diterima menurut tanggal bayar; belum dibayar = sisa tagihan
        // (sama dengan ringkasan di daftar invoice). Nilai invoice = yang ditagih.
        $invoices = $this->invoices();
        $unpaid   = $this->unpaid($invoices);
        $overdue  = $unpaid->filter(fn (Invoice $invoice) => $invoice->due_date && Carbon::parse($invoice->due_date)->lt($now->copy()->startOfDay()));
        $left     = fn ($group) => (float) $group->sum(fn (Invoice $invoice) => FinanceOverview::invoiceUnpaid($invoice));

        $stats = (object) [
            'total_revenue'         => $this->received(ReportPeriod::all()),
            'current_month_revenue' => $this->received(ReportPeriod::between($now->copy()->startOfMonth(), $now)),
            'pending_count'         => $unpaid->count(),
            'pending_total'         => $left($unpaid),
            'overdue_count'         => $overdue->count(),
            'overdue_total'         => $left($overdue),
        ];

        // Recent invoices
        $recentInvoices = Invoice::whereBetween('created_at', [$startDate, $endDate])
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get();

        // Status distribution
        $distribution = (object) [];

        foreach (['paid', 'partial', 'pending', 'cancelled', 'draft'] as $status) {
            $group = $invoices->where('status', $status);
            $distribution->{$status} = $this->billed($group);
            $distribution->{"{$status}_count"} = $group->count();
        }

        return [
            'stats' => $stats,
            'recent' => $recentInvoices,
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
        return Invoice::with('parentInvoice')->get();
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
        $period = ReportPeriod::between(Carbon::parse($this->dateFrom ?? now()->startOfMonth()), Carbon::parse($this->dateTo ?? now()));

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

    public function getTransactionsData(): array
    {
        $startDate = $this->dateFrom ? Carbon::parse($this->dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $endDate = $this->dateTo ? Carbon::parse($this->dateTo)->endOfDay() : Carbon::now()->endOfDay();

        $transactions = Transaction::with('paymentAccount')
            ->whereBetween('transaction_date', [$startDate, $endDate])
            ->orderBy('transaction_date', 'desc')
            ->limit(50)
            ->get();

        $accounts = PaymentAccount::active()->with('transactions')->get();

        // Pindah uang ke Kas Kecil tidak dihitung masuk/keluar.
        $sum = fn (string $type) => (float) Transaction::external()->whereBetween('transaction_date', [$startDate, $endDate])->where('type', $type)->sum('amount');
        $summary = [
            'total_in' => $sum('in'),
            'total_out' => $sum('out'),
            'net' => $sum('in') - $sum('out'),
        ];

        return [
            'transactions' => $transactions,
            'accounts' => $accounts,
            'summary' => $summary,
        ];
    }

    // ============================================
    // PIPELINE DATA
    // ============================================

    public function getPipelineData(): array
    {
        $deals = Deal::with('quotations')->get();

        // Pipeline stages
        $stages = [
            'Negosiasi' => ['count' => 0, 'value' => 0],
            'Menunggu Pembayaran' => ['count' => 0, 'value' => 0],
            'Dalam Tahap Project' => ['count' => 0, 'value' => 0],
            'Selesai' => ['count' => 0, 'value' => 0],
        ];

        foreach ($deals as $deal) {
            $dealValue = $deal->quotations->where('status', 'Approved')->sum('grand_total');
            if (isset($stages[$deal->status])) {
                $stages[$deal->status]['count']++;
                $stages[$deal->status]['value'] += $dealValue;
            }
        }

        // Client data
        $totalClients = Deal::distinct('nama_perusahaan')->count('nama_perusahaan');
        $totalRevenue = Quotation::where('status', 'Approved')->sum('grand_total');
        $avgClientValue = $totalClients > 0 ? $totalRevenue / $totalClients : 0;

        // Quotations
        $quotations = Quotation::with(['deal', 'user'])
            ->whereBetween('created_at', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
            ->orderBy('created_at', 'desc')
            ->limit(15)
            ->get();

        return [
            'stages' => $stages,
            'total_pipeline' => $stages['Negosiasi']['value'] + $stages['Menunggu Pembayaran']['value'],
            'clients' => $totalClients,
            'revenue' => $totalRevenue,
            'avg_client' => $avgClientValue,
            'quotations' => $quotations,
            'pending_quotations' => Quotation::where('status', 'Pending')->count(),
            'approved_quotations' => Quotation::where('status', 'Approved')->count(),
        ];
    }

    // ============================================
    // ASSETS DATA
    // ============================================

    public function getAssetsData(): array
    {
        $startDate = $this->dateFrom ? Carbon::parse($this->dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $endDate = $this->dateTo ? Carbon::parse($this->dateTo)->endOfDay() : Carbon::now()->endOfMonth();

        $allAssets = Asset::with('user')
            ->whereBetween('tanggal_pembelian', [$startDate, $endDate])
            ->orderBy('tanggal_pembelian', 'desc')
            ->paginate(10, ['*'], 'assets_page');

        $totalValue = Asset::whereBetween('tanggal_pembelian', [$startDate, $endDate])->sum('harga_barang');

        $byCondition = [
            'Baik' => Asset::whereBetween('tanggal_pembelian', [$startDate, $endDate])->where('kondisi', 'Baik')->count(),
            'Rusak Ringan' => Asset::whereBetween('tanggal_pembelian', [$startDate, $endDate])->where('kondisi', 'Rusak Ringan')->count(),
            'Rusak Berat' => Asset::whereBetween('tanggal_pembelian', [$startDate, $endDate])->where('kondisi', 'Rusak Berat')->count(),
        ];

        return [
            'all' => $allAssets,
            'total' => Asset::whereBetween('tanggal_pembelian', [$startDate, $endDate])->count(),
            'total_value' => $totalValue,
            'by_condition' => $byCondition,
        ];
    }

    // ============================================
    // PROJECTS DATA
    // ============================================

    public function getProjectsData(): array
    {
        $startDate = $this->dateFrom ? Carbon::parse($this->dateFrom)->startOfDay() : Carbon::now()->startOfMonth();
        $endDate = $this->dateTo ? Carbon::parse($this->dateTo)->endOfDay() : Carbon::now()->endOfMonth();

        $allProjects = Project::with(['Deal', 'tasks'])
            ->whereBetween('timeline_mulai', [$startDate, $endDate])
            ->orderBy('timeline_mulai', 'desc')
            ->paginate(10, ['*'], 'projects_page');

        $byStatus = [
            'Not Started' => Project::whereBetween('timeline_mulai', [$startDate, $endDate])->where('status', 'Not Started')->count(),
            'On Progress' => Project::whereBetween('timeline_mulai', [$startDate, $endDate])->where('status', 'On Progress')->count(),
            'Completed' => Project::whereBetween('timeline_mulai', [$startDate, $endDate])->where('status', 'Completed')->count(),
            'Cancelled' => Project::whereBetween('timeline_mulai', [$startDate, $endDate])->where('status', 'Cancelled')->count(),
        ];

        return [
            'all' => $allProjects,
            'total' => Project::whereBetween('timeline_mulai', [$startDate, $endDate])->count(),
            'active' => Project::whereBetween('timeline_mulai', [$startDate, $endDate])->where('status', 'On Progress')->count(),
            'completed' => Project::whereBetween('timeline_mulai', [$startDate, $endDate])->where('status', 'Completed')->count(),
            'by_status' => $byStatus,
        ];
    }

    // ============================================
    // TABS
    // ============================================

    public function getTabs(): array
    {
        return [
            'overview' => ['label' => 'Overview', 'icon' => 'chart-pie'],
            'revenue' => ['label' => 'Revenue', 'icon' => 'currency-dollar'],
            'expenses' => ['label' => 'Advance & Expense', 'icon' => 'credit-card'],
            'transactions' => ['label' => 'Transactions', 'icon' => 'arrows-right-left'],
            'pipeline' => ['label' => 'Pipeline', 'icon' => 'funnel'],
            'assets' => ['label' => 'Assets', 'icon' => 'cube'],
            'projects' => ['label' => 'Projects', 'icon' => 'folder'],
        ];
    }
}
