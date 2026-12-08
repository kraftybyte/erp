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
    protected static ?string $title = 'Financial Analytics Dashboard';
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

        // Nilai invoice = yang ditagih (DP sebesar DP-nya, pelunasan sisa setelah DP).
        $invoices = $this->invoices();
        $paid     = $invoices->where('status', 'paid');
        $pending  = $invoices->where('status', 'pending');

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

            // Revenue
            'revenue' => [
                'all_time' => $this->billed($paid),
                'year_to_date' => $this->billed($this->between($paid, 'date', $startOfYear, now())),
                'period' => $this->billed($this->between($paid, 'date', $startDate, $endDate)),
                'pending' => $this->billed($pending),
                'pending_count' => $pending->count(),
            ],

            // Expenses
            'expenses' => [
                'all_time' => Expense::sum('amount'),
                'year_to_date' => Expense::whereBetween('submission_date', [$startOfYear, now()])->sum('amount'),
                'period' => Expense::whereBetween('submission_date', [$startDate, $endDate])->sum('amount'),
                'pending' => Expense::where('status', 'Pending')->sum('amount'),
                'pending_count' => Expense::where('status', 'Pending')->count(),
            ],

            // Advances
            'advances' => [
                'all_time' => Advance::sum('amount'),
                'year_to_date' => Advance::whereBetween('submission_date', [$startOfYear, now()])->sum('amount'),
                'period' => Advance::whereBetween('submission_date', [$startDate, $endDate])->sum('amount'),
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
                // monthly_out dihitung dari Expense + Advance (semua status)
                'monthly_in' => $this->billed($this->between($paid, 'date', $startOfMonth, now())),
                'monthly_out' => Expense::whereBetween('submission_date', [$startOfMonth, now()])->sum('amount')
                    + Advance::whereBetween('submission_date', [$startOfMonth, now()])->sum('amount'),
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

        // Invoice stats. Nilai invoice = yang ditagih (DP sebesar DP-nya, pelunasan sisa setelah DP).
        $invoices = $this->invoices();
        $paid     = $invoices->where('status', 'paid');
        $pending  = $invoices->where('status', 'pending');
        $overdue  = $pending->filter(fn (Invoice $invoice) => $invoice->due_date && Carbon::parse($invoice->due_date)->lt($now->copy()->startOfDay()));

        $stats = (object) [
            'total_revenue'         => $this->billed($paid),
            'current_month_revenue' => $this->billed($this->between($paid, 'created_at', $now->copy()->startOfMonth(), $now->copy()->endOfMonth())),
            'pending_count'         => $pending->count(),
            'pending_total'         => $this->billed($pending),
            'overdue_count'         => $overdue->count(),
            'overdue_total'         => $this->billed($overdue),
        ];

        // Recent invoices
        $recentInvoices = Invoice::whereBetween('created_at', [$startDate, $endDate])
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get();

        // Monthly trend (last 12 months)
        $monthlyTrend = [];
        for ($i = 11; $i >= 0; $i--) {
            $month = Carbon::now()->subMonthsNoOverflow($i);
            $monthlyTrend[] = [
                'month' => $month->format('M Y'),
                'paid' => $this->billed($this->between($paid, 'created_at', $month->copy()->startOfMonth(), $month->copy()->endOfMonth())),
                'pending' => $this->billed($this->between($pending, 'created_at', $month->copy()->startOfMonth(), $month->copy()->endOfMonth())),
            ];
        }

        // Status distribution
        $distribution = (object) [];

        foreach (['paid', 'pending', 'cancelled', 'draft'] as $status) {
            $group = $invoices->where('status', $status);
            $distribution->{$status} = $this->billed($group);
            $distribution->{"{$status}_count"} = $group->count();
        }

        return [
            'stats' => $stats,
            'recent' => $recentInvoices,
            'trend' => $monthlyTrend,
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

    private function between(\Illuminate\Support\Collection $invoices, string $field, Carbon $from, Carbon $to): \Illuminate\Support\Collection
    {
        return $invoices->filter(fn (Invoice $invoice) => $invoice->{$field} && Carbon::parse($invoice->{$field})->between($from, $to));
    }

    // ============================================
    // ADVANCE & EXPENSE (laporan untuk orang awam)
    // ============================================

    /**
     * Laporan advance & expense pada periode filter, dari FinanceOverview
     * (angka yang sama dengan /laporan di bot dan ekspor): pengajuan yang
     * ditolak tidak dihitung, "sudah keluar" = expense dibayar + advance
     * dicairkan, periode menurut tanggal pengajuan. Uang muka yang belum
     * dilaporkan dihitung dari semua advance yang masih berjalan.
     */
    public function getSpendingReport(): array
    {
        $period   = ReportPeriod::between(Carbon::parse($this->dateFrom ?? now()->startOfMonth()), Carbon::parse($this->dateTo ?? now()));
        $finance  = app(FinanceOverview::class)->forPeriod($period);
        $expense  = $finance->expenses();
        $advance  = $finance->advances();
        $advances = $finance->advanceRows()->reject(fn (array $row) => $row['advance']->status === Advance::STATUS_DITOLAK);

        $spent    = $expense['paid']['amount'] + $advance['disbursed']['amount'];
        $before   = $this->previousPeriod($period);
        $previous = array_sum($this->spentIn($before));
        $waiting  = ['count' => $expense['pending']['count'] + $advance['pending']['count'], 'amount' => $expense['pending']['amount'] + $advance['pending']['amount']];
        $approved = ['count' => $expense['approved']['count'] + $advance['approved']['count'], 'amount' => $expense['approved']['amount'] + $advance['approved']['amount']];

        $open = app(FinanceOverview::class)->openAdvances()->filter(fn (array $row) => $row['outstanding'] > 0 || $row['overrun'] > 0);

        $categories = $this->shares(
            $finance->expenseByCategory()->map(fn (array $row) => ['label' => $row['label'], 'amount' => $row['paid']])
                ->concat($advances->map(fn (array $row) => ['label' => $row['advance']->category ?: 'Tanpa kategori', 'amount' => $row['disbursed']])),
            $spent,
        );

        // Bulan-bulan periode itu (tahun ini = Jan–Des), minimal 6 dan maksimal 12 bulan.
        $from   = CarbonImmutable::parse($period->from);
        $to     = CarbonImmutable::parse($period->to);
        $months = min(max(($to->year - $from->year) * 12 + $to->month - $from->month + 1, 6), 12);
        $trend  = collect(range($months - 1, 0))->map(function (int $back) use ($to) {
            $month = $to->startOfMonth()->subMonthsNoOverflow($back);
            [$expense, $advance] = $this->spentIn(ReportPeriod::between($month, $month->endOfMonth()));

            return ['label' => $month->locale('id')->translatedFormat('M Y'), 'expense' => $expense, 'advance' => $advance, 'total' => $expense + $advance];
        });

        return [
            'period'   => $period->label(),
            'summary'  => $this->spendingSummary($spent, $expense['paid']['amount'], $advance['disbursed']['amount'], $previous, $before->label(), $waiting, $approved, $categories->first(), $open),
            'cards'    => [
                ['label' => 'Sudah keluar', 'value' => $spent, 'tone' => 'strong',
                    'note' => 'Expense ' . Money::short($expense['paid']['amount']) . ' · Advance ' . Money::short($advance['disbursed']['amount']),
                    'change' => $previous > 0 ? ['percent' => (int) round(($spent - $previous) / $previous * 100), 'label' => $before->label()] : null],
                ['label' => 'Menunggu persetujuan', 'value' => $waiting['amount'], 'tone' => 'warning', 'note' => $waiting['count'] . ' pengajuan belum diputuskan'],
                ['label' => 'Disetujui, belum dibayar', 'value' => $approved['amount'], 'tone' => 'info', 'note' => $approved['count'] . ' pengajuan menunggu dibayar'],
                ['label' => 'Uang muka belum dilaporkan', 'value' => (float) $open->sum('outstanding'), 'tone' => 'danger',
                    'note' => $open->where('outstanding', '>', 0)->count() . ' advance, dari semua periode'],
            ],
            'trend'      => $trend,
            'trend_max'  => max((float) $trend->max('total'), 1),
            'categories' => $categories,
            'projects'   => $this->shares(
                $finance->expenseByProject()->map(fn (array $row) => ['label' => $row['label'], 'amount' => $row['paid']])
                    ->concat($finance->advanceByProject()->map(fn (array $row) => ['label' => $row['label'], 'amount' => $row['disbursed']])),
                $spent,
            ),
            'people'     => $this->shares(
                $finance->expenseRows()->map(fn (Expense $row) => ['label' => $row->user?->fullName ?? 'Tanpa nama', 'amount' => $finance->expensePaidAmount($row)])
                    ->concat($advances->map(fn (array $row) => ['label' => $row['advance']->user?->fullName ?? 'Tanpa nama', 'amount' => $row['disbursed']])),
                $spent,
            ),
            'items'      => $this->topItems($period),
            'open'       => $open->sortByDesc(fn (array $row) => $row['outstanding'] + $row['overrun'])->take(8)->values(),
            'open_count' => $open->count(),
        ];
    }

    /**
     * Kalimat pembuka laporan, untuk yang tidak terbiasa membaca angka.
     *
     * @return array<int, string>
     */
    private function spendingSummary(float $spent, float $expense, float $advance, float $previous, string $previousLabel, array $waiting, array $approved, ?array $topCategory, \Illuminate\Support\Collection $open): array
    {
        $lines = [];

        if ($spent > 0) {
            $line = Money::short($spent) . ' sudah keluar untuk pengeluaran tim: ' . Money::short($expense) . ' penggantian (expense) dan '
                . Money::short($advance) . ' uang muka (advance).';

            if ($previous > 0) {
                $change = (int) round(($spent - $previous) / $previous * 100);
                $line  .= ' ' . match (true) {
                    $change > 0 => "Naik {$change}% dari {$previousLabel} (" . Money::short($previous) . ').',
                    $change < 0 => 'Turun ' . abs($change) . "% dari {$previousLabel} (" . Money::short($previous) . ').',
                    default     => "Sama dengan {$previousLabel}.",
                };
            }

            $lines[] = $line;
        } else {
            $lines[] = 'Belum ada expense yang dibayar atau advance yang dicairkan di periode ini.';
        }

        if ($topCategory && $topCategory['share'] >= 1 && $topCategory['label'] !== 'Tanpa kategori') {
            $lines[] = "Paling banyak untuk {$topCategory['label']}: " . Money::short($topCategory['amount']) . " ({$topCategory['share']}% dari yang keluar).";
        }

        if ($waiting['count'] > 0) {
            $lines[] = "{$waiting['count']} pengajuan senilai " . Money::short($waiting['amount']) . ' masih menunggu persetujuan.';
        }

        if ($approved['count'] > 0) {
            $lines[] = "{$approved['count']} pengajuan (" . Money::short($approved['amount']) . ') sudah disetujui tapi belum dibayar.';
        }

        if (($outstanding = (float) $open->sum('outstanding')) > 0) {
            $lines[] = Money::short($outstanding) . ' uang muka dari ' . $open->where('outstanding', '>', 0)->count() . ' advance belum dilaporkan pemakaiannya (belum ada struk/realisasi).';
        }

        return $lines;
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

    /**
     * Barang/jasa yang paling banyak dibeli: item expense (tanpa yang ditolak)
     * dan item realisasi advance, digabung menurut nama.
     *
     * @return \Illuminate\Support\Collection<int, array{label: string, amount: float, count: int}>
     */
    private function topItems(ReportPeriod $period): \Illuminate\Support\Collection
    {
        $expenseItems = \App\Models\ItemExpense::whereHas('expense', fn ($query) => $period->apply($query, 'submission_date')->where('status', '!=', 'Ditolak'))
            ->get(['name', 'quantity', 'price'])
            ->map(fn ($item) => ['label' => (string) $item->name, 'amount' => (float) $item->quantity * (float) $item->price]);

        $realisasiItems = RealisasiItem::whereHas('realizasi.advance', fn ($query) => $period->apply($query, 'submission_date'))
            ->get(['name', 'subtotal'])
            ->map(fn ($item) => ['label' => (string) $item->name, 'amount' => (float) $item->subtotal]);

        return $expenseItems->concat($realisasiItems)
            ->filter(fn (array $item) => trim($item['label']) !== '')
            ->groupBy(fn (array $item) => \Illuminate\Support\Str::of($item['label'])->squish()->lower()->toString())
            ->map(fn ($group) => ['label' => \Illuminate\Support\Str::of($group->first()['label'])->squish()->toString(), 'amount' => (float) $group->sum('amount'), 'count' => $group->count()])
            ->sortByDesc('amount')
            ->take(8)
            ->values();
    }

    /** [expense dibayar, advance dicairkan] pada periode itu. */
    private function spentIn(ReportPeriod $period): array
    {
        $finance = app(FinanceOverview::class)->forPeriod($period);

        return [$finance->expenses()['paid']['amount'], $finance->advances()['disbursed']['amount']];
    }

    /**
     * Pembanding: bulan penuh dengan bulan-bulan penuh sebelumnya (Desember →
     * November), rentang lain dengan rentang sepanjang itu tepat sebelumnya.
     */
    private function previousPeriod(ReportPeriod $period): ReportPeriod
    {
        $from = CarbonImmutable::parse($period->from);
        $to   = CarbonImmutable::parse($period->to);

        if ($from->eq($from->startOfMonth()) && $to->eq($to->endOfMonth()->startOfDay())) {
            $months = ($to->year - $from->year) * 12 + $to->month - $from->month + 1;

            return ReportPeriod::between($from->subMonthsNoOverflow($months), $from->subDay());
        }

        $days = (int) round(abs($from->diffInDays($to))) + 1;

        return ReportPeriod::between($from->subDays($days), $from->subDay());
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

        $summary = [
            'total_in' => Transaction::whereBetween('transaction_date', [$startDate, $endDate])->where('type', 'in')->sum('amount'),
            'total_out' => Transaction::whereBetween('transaction_date', [$startDate, $endDate])->where('type', 'out')->sum('amount'),
            'net' => Transaction::whereBetween('transaction_date', [$startDate, $endDate])->where('type', 'in')->sum('amount')
                - Transaction::whereBetween('transaction_date', [$startDate, $endDate])->where('type', 'out')->sum('amount'),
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
