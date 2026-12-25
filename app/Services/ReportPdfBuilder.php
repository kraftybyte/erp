<?php

namespace App\Services;

use App\Helpers\ClientLabel;
use App\Models\Advance;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PayrollComponent;
use App\Models\RealisasiItem;
use App\Models\User;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Isi export PDF (tampilannya di ReportPdf). Angkanya dari FinanceOverview,
 * FakturCollector, dan AssetDepreciation, jadi sama dengan versi Excel dan bot.
 */
class ReportPdfBuilder
{
    /** Sisa sampai 5% dari tagihan biasanya potongan pajak atau selisih, bukan tunggakan. */
    private const SMALL_REMAINDER = 0.05;

    private const FOOTER = 'Sumber: ERP. Proforma tidak dihitung.';

    public function __construct(private FinanceOverview $overview) {}

    /**
     * Semua tagihan yang belum lunas per hari ini.
     *
     * @param  Builder<Invoice>  $allowed  invoice yang boleh dilihat pemakai
     */
    public function unpaidInvoices(Builder $allowed): DomPdf
    {
        $invoices = $this->overview->unpaidInvoices()
            ->whereIn('id', $allowed->pluck('id'))
            ->load('invoicesItems')
            ->sortByDesc(fn (Invoice $i) => FinanceOverview::invoiceUnpaid($i))
            ->values();

        [$partial, $untouched] = $invoices->partition(fn (Invoice $i) => (float) $i->paid > 0);

        $unpaid  = fn (Collection $rows) => (float) $rows->sum(fn (Invoice $i) => FinanceOverview::invoiceUnpaid($i));
        $overdue = fn (Collection $rows) => $rows->filter(fn (Invoice $i) => $i->due_date && Carbon::parse($i->due_date)->lt(today()));
        $note    = fn (Collection $rows) => ($late = $overdue($rows))->isEmpty() ? 'Belum ada yang lewat jatuh tempo'
            : $this->rp($unpaid($late)) . ' dari ' . $late->count() . ' invoice sudah lewat jatuh tempo';

        [$small, $real] = $invoices->partition(fn (Invoice $i) => (float) $i->paid > 0
            && FinanceOverview::invoiceUnpaid($i) <= FinanceOverview::invoiceValue($i) * self::SMALL_REMAINDER);

        $untouchedTitle = $untouched->count() . ' invoice belum ada pembayaran';
        $partialTitle   = $partial->count() . ' invoice baru dibayar sebagian';

        return ReportPdf::make([[
            'title' => 'Tagihan belum dibayar',
            'total' => $unpaid($invoices),
            'parts' => [
                ['label' => $untouchedTitle, 'value' => $unpaid($untouched), 'note' => $note($untouched)],
                ['label' => $partialTitle, 'value' => $unpaid($partial), 'note' => $note($partial)],
            ],
            'bars'  => [$this->clientBars($invoices, fn (Invoice $i) => (float) $i->paid > 0
                ? [0.0, FinanceOverview::invoiceUnpaid($i)]
                : [FinanceOverview::invoiceUnpaid($i), 0.0])],
            'lists' => [
                ['title' => 'Tagih duluan', 'items' => $overdue($real)->take(3)
                    ->map(fn (Invoice $i) => [FinanceOverview::invoiceUnpaid($i), $i->uuid, ClientLabel::invoice($i)])->values()->all()],
                ['title' => 'Sisa kecil, pastikan dulu', 'items' => $small->take(4)
                    ->map(fn (Invoice $i) => [FinanceOverview::invoiceUnpaid($i), $i->uuid, ClientLabel::invoice($i) . ': cek potongan pajak atau selisih'])->values()->all()],
            ],
            'tables' => [
                [
                    'title'   => $untouchedTitle,
                    'late'    => true,
                    'columns' => [['No. invoice', 18, 'strong'], ['Klien', 29, 'text'], ['Pekerjaan', 24, 'text'], ['Jatuh tempo', 13, 'due'], ['Nilai', 16, 'money']],
                    'rows'    => $untouched->map(fn (Invoice $i) => [$i->uuid, ClientLabel::invoice($i), $this->work($i), $i->due_date, FinanceOverview::invoiceUnpaid($i)])->values()->all(),
                    'total'   => ['Total', $unpaid($untouched)],
                ],
                [
                    'title'   => $partialTitle,
                    'late'    => true,
                    'columns' => [['No. invoice', 18, 'strong'], ['Klien', 23, 'text'], ['Pekerjaan', 18, 'text'], ['Jatuh tempo', 12, 'due'], ['Ditagih', 14.5, 'soft'], ['Sisa', 14.5, 'money']],
                    'rows'    => $partial->map(fn (Invoice $i) => [$i->uuid, ClientLabel::invoice($i), $this->work($i), $i->due_date, FinanceOverview::invoiceValue($i), FinanceOverview::invoiceUnpaid($i)])->values()->all(),
                    'total'   => ['Total sisa', $unpaid($partial)],
                ],
            ],
        ]], self::FOOTER);
    }

    /**
     * @param  Collection<int, Invoice>  $invoices
     * @param  array<int, string>  $filters
     */
    public function invoices(Collection $invoices, array $filters = []): DomPdf
    {
        return ReportPdf::make([$this->invoiceSection($invoices, $this->filterText($filters))], self::FOOTER);
    }

    /** @param array<int, string> $filters */
    public function expenses(Builder $query, array $filters = []): DomPdf
    {
        return ReportPdf::make([$this->expenseSection($query->with('user', 'project.deal')->get(), $this->filterText($filters))], 'Sumber: ERP. Pengajuan yang ditolak tidak dihitung.');
    }

    /** @param array<int, string> $filters */
    public function advances(Builder $query, array $filters = []): DomPdf
    {
        return ReportPdf::make([$this->advanceSection($this->overview->advanceRows($query), $this->filterText($filters))], 'Sumber: ERP. Pengajuan yang ditolak tidak dihitung.');
    }

    /** Laporan keuangan dari bot: invoice, expense, dan advance satu periode. */
    public function finance(ReportPeriod $period): DomPdf
    {
        $overview = $this->overview->forPeriod($period);
        $label    = $period->label();

        return ReportPdf::make([
            $this->invoiceSection($overview->invoiceRows(), $label),
            $this->expenseSection($overview->expenseRows(), $label),
            $this->advanceSection($overview->advanceRows(), $label, items: false),
        ], 'Sumber: ERP. Proforma dan pengajuan yang ditolak tidak dihitung.');
    }

    public function faktur(ReportPeriod $period): DomPdf
    {
        $faktur   = app(FakturCollector::class);
        $keluaran = $faktur->keluaran($period);
        $masukan  = $faktur->masukan($period);

        [$done, $missing]   = $keluaran->partition(fn (array $row) => $row['faktur'] !== null);
        [$proven, $without] = $masukan->partition(fn (array $row) => $row['files'] !== []);

        return ReportPdf::make([
            [
                'title'    => 'PPN keluaran',
                'subtitle' => $period->label(),
                'total'    => $keluaran->sum('ppn'),
                'parts'    => [
                    ['label' => $done->count() . ' invoice sudah ada faktur pajak', 'value' => $done->sum('ppn'), 'note' => 'DPP ' . $this->rp($done->sum('dpp'))],
                    ['label' => $missing->count() . ' invoice belum ada faktur pajak', 'value' => $missing->sum('ppn'), 'note' => 'DPP ' . $this->rp($missing->sum('dpp'))],
                ],
                'bars'     => [$this->bars('Per klien', $keluaran, fn (array $row) => ClientLabel::of(null, $row['invoice']->nama_perusahaan),
                    fn (array $row) => $row['faktur'] !== null ? [$row['ppn'], 0.0] : [0.0, $row['ppn']])],
                'tables'   => [[
                    'title'   => 'Faktur keluaran',
                    'columns' => [['Tanggal', 13, 'date'], ['No. invoice', 18, 'strong'], ['Klien', 23, 'text'], ['No. faktur pajak', 18, 'text'], ['DPP', 14, 'soft'], ['PPN', 14, 'money']],
                    'rows'    => $keluaran->map(fn (array $row) => [
                        $row['invoice']->date, $row['invoice']->uuid,
                        implode('. ', array_filter([$row['invoice']->nama_perusahaan, $row['note']])),
                        $row['faktur'] ?? 'Belum ada', $row['dpp'], $row['ppn'],
                    ])->all(),
                    'total'   => ['Total PPN', $keluaran->sum('ppn')],
                ]],
            ],
            [
                'title'    => 'Nota dan struk masukan',
                'subtitle' => $period->label(),
                'total'    => $masukan->sum('amount'),
                'parts'    => [
                    ['label' => $proven->count() . ' ada filenya', 'value' => $proven->sum('amount')],
                    ['label' => $without->count() . ' belum ada filenya', 'value' => $without->sum('amount')],
                ],
                'bars'     => [$this->bars('Per project', $masukan, fn (array $row) => $row['project'],
                    fn (array $row) => $row['files'] !== [] ? [$row['amount'], 0.0] : [0.0, $row['amount']])],
                'tables'   => [[
                    'title'   => 'Rincian nota dan struk',
                    'columns' => [['Tanggal', 13, 'date'], ['Sumber', 11, 'text'], ['Pengaju', 15, 'text'], ['Project', 23, 'text'], ['Keterangan', 23, 'text'], ['Nominal', 15, 'money']],
                    'rows'    => $masukan->map(fn (array $row) => [$row['date'], $row['source'], $row['user'], $row['project'], $row['description'], $row['amount']])->all(),
                    'total'   => ['Total', $masukan->sum('amount')],
                ]],
            ],
        ], self::FOOTER);
    }

    public function depreciation(int $year): DomPdf
    {
        $rows  = collect(app(AssetDepreciation::class)->yearRows($year));
        $owned = $rows->reject(fn (array $row) => $row['disposed']);

        return ReportPdf::make([[
            'title'    => 'Aset dan penyusutan',
            'subtitle' => "Harga perolehan aset yang masih dimiliki, tahun buku {$year}",
            'total'    => $owned->sum('cost'),
            'parts'    => [
                ['label' => "Nilai buku 31 Des {$year}", 'value' => $owned->sum('book'), 'note' => $owned->count() . ' aset'],
                ['label' => "Akumulasi penyusutan s.d. 31 Des {$year}", 'value' => $owned->sum('after'), 'note' => "Penyusutan tahun {$year}: " . $this->rp($rows->sum('depreciation'))],
            ],
            'bars'     => [$this->bars('Per kelompok', $owned, fn (array $row) => $row['group'], fn (array $row) => [$row['book'], $row['after']])],
            'tables'   => [[
                'title'   => "Penyusutan {$year}",
                'columns' => [['Aset', 24, 'strong'], ['Perolehan', 13, 'date'], ['Kelompok', 19, 'text'], ['Harga', 14.5, 'soft'], ["Penyusutan {$year}", 15, 'soft'], ['Nilai buku', 14.5, 'money']],
                'rows'    => $rows->map(fn (array $row) => [
                    $row['asset']->nama_barang . ($row['asset']->tanggal_dilepas ? ' (dilepas ' . $this->day($row['asset']->tanggal_dilepas) . ')' : ''),
                    $row['asset']->tanggal_pembelian, $row['group'], $row['cost'], $row['depreciation'], $row['disposed'] ? null : $row['book'],
                ])->all(),
                'total'   => ['Total nilai buku', $owned->sum('book')],
            ]],
        ]], 'Sumber: ERP. Penyusutan menurut kelompok harta pajak.');
    }

    /** @param array<int, string> $filters */
    public function employees(Builder $query, array $filters = []): DomPdf
    {
        $employees           = $query->with('payrollComponents')->get();
        [$active, $inactive] = $employees->partition(fn (User $user) => (bool) $user->is_active);
        $sum                 = fn (User $user, string $type) => (float) $user->payrollComponents->where('type', $type)->sum('amount');

        $tables = [[
            'title'   => 'Daftar karyawan',
            'columns' => [['Nama', 22, 'strong'], ['NIK', 18, 'text'], ['Jabatan dan divisi', 22, 'text'], ['Kontak', 27, 'text'], ['Status', 11, 'text']],
            'rows'    => $employees->map(fn (User $user) => [
                $this->name($user), $user->nik, implode(', ', array_filter([$user->position, $user->division])),
                implode(', ', array_filter([$user->phone, $user->email])), $user->is_active ? 'Aktif' : 'Nonaktif',
            ])->all(),
        ]];

        // Gaji hanya untuk yang boleh mengelola gaji, sama dengan Excel-nya.
        if (Payroll::canManage(Auth::user())) {
            $paid = $employees->filter(fn (User $user) => $user->payrollComponents->isNotEmpty())->values();
            $net  = fn (User $user) => $sum($user, PayrollComponent::EARNING) - $sum($user, PayrollComponent::DEDUCTION);

            $tables[] = [
                'title'   => 'Gaji per bulan',
                'columns' => [['Nama', 34, 'strong'], ['Pendapatan', 22, 'soft'], ['Potongan', 22, 'soft'], ['Take home pay', 22, 'money']],
                'rows'    => $paid->map(fn (User $user) => [$this->name($user), $sum($user, PayrollComponent::EARNING), $sum($user, PayrollComponent::DEDUCTION), $net($user)])->all(),
                'total'   => ['Total take home pay', $paid->sum($net)],
            ];
        }

        return ReportPdf::make([[
            'title'    => 'Data karyawan',
            'subtitle' => $this->filterText($filters),
            'unit'     => 'orang',
            'total'    => $employees->count(),
            'parts'    => [
                ['label' => 'Aktif', 'value' => $active->count()],
                ['label' => 'Nonaktif', 'value' => $inactive->count()],
            ],
            'bars'     => [$this->bars('Per divisi', $employees, fn (User $user) => $user->division, fn (User $user) => $user->is_active ? [1, 0] : [0, 1])],
            'tables'   => $tables,
        ]], 'Sumber: ERP');
    }

    /** @param Collection<int, Invoice> $invoices */
    private function invoiceSection(Collection $invoices, string $subtitle): array
    {
        $invoices = $invoices
            ->filter(fn (Invoice $i) => $i->type === 'sale' && ! in_array(strtolower((string) $i->status), FinanceOverview::INVOICE_CANCELLED, true))
            ->values()
            ->load('invoicesItems', 'parentInvoice');

        $value  = fn (Invoice $i) => FinanceOverview::invoiceValue($i);
        $unpaid = fn (Invoice $i) => FinanceOverview::invoiceUnpaid($i);
        $open   = $invoices->filter(fn (Invoice $i) => $unpaid($i) > 0);
        $late   = $open->filter(fn (Invoice $i) => $i->due_date && Carbon::parse($i->due_date)->lt(today()));

        return [
            'title'    => 'Invoice ditagih',
            'subtitle' => $subtitle,
            'total'    => $invoices->sum($value),
            'parts'    => [
                ['label' => 'Sudah dibayar', 'value' => $invoices->sum($value) - $open->sum($unpaid), 'note' => ($invoices->count() - $open->count()) . ' invoice lunas'],
                ['label' => 'Belum dibayar', 'value' => $open->sum($unpaid), 'note' => $open->count() . ' invoice, ' . $late->count() . ' lewat jatuh tempo'],
            ],
            'bars'     => [$this->clientBars($invoices, fn (Invoice $i) => [$value($i) - $unpaid($i), $unpaid($i)])],
            'tables'   => [[
                'title'   => $invoices->count() . ' invoice',
                'columns' => [['Tanggal', 13, 'date'], ['No. invoice', 18, 'strong'], ['Klien', 22, 'text'], ['Pekerjaan', 18, 'text'], ['Ditagih', 14.5, 'money'], ['Sisa', 14.5, 'soft']],
                'rows'    => $invoices->map(fn (Invoice $i) => [$i->date, $i->uuid, ClientLabel::invoice($i), $this->work($i), $value($i), $unpaid($i) ?: null])->all(),
                'total'   => ['Total ditagih', $invoices->sum($value)],
            ]],
        ];
    }

    /** @param Collection<int, Expense> $expenses */
    private function expenseSection(Collection $expenses, string $subtitle): array
    {
        [$rejected, $active] = $expenses->partition(fn (Expense $e) => $e->status === 'Ditolak');
        [$paid, $open]       = $active->partition(fn (Expense $e) => $this->overview->isExpensePaid($e));

        $amount  = fn (Expense $e) => (float) $e->amount;
        $split   = fn (Expense $e) => $this->overview->isExpensePaid($e) ? [$amount($e), 0.0] : [0.0, $amount($e)];
        $columns = [['Tanggal', 13, 'date'], ['Pengaju', 15, 'text'], ['Kategori', 15, 'text'], ['Keterangan', 28, 'text'], ['Status', 13, 'text'], ['Nominal', 16, 'money']];
        $rows    = fn (Collection $list) => $list->map(fn (Expense $e) => [$e->submission_date, $this->name($e->user), $e->category, $e->keterangan_expense, $e->status, $amount($e)])->values()->all();

        return [
            'title'    => 'Expense',
            'subtitle' => $subtitle,
            'total'    => $active->sum($amount),
            'parts'    => [
                ['label' => 'Sudah dibayar', 'value' => $paid->sum($amount), 'note' => $paid->count() . ' pengajuan'],
                ['label' => 'Belum dibayar', 'value' => $open->sum($amount), 'note' => $open->count() . ' pengajuan'],
            ],
            'bars'     => [$this->bars('Per kategori', $active, fn (Expense $e) => $e->category, $split)],
            'tables'   => [
                ['title' => $active->count() . ' pengajuan expense', 'columns' => $columns, 'rows' => $rows($active), 'total' => ['Total', $active->sum($amount)]],
                ['title' => $rejected->count() . ' expense ditolak', 'note' => 'Tidak dihitung di total.', 'columns' => $columns, 'rows' => $rows($rejected)],
            ],
        ];
    }

    /** @param Collection<int, array{advance: Advance, disbursed: float, realized: float, returned: float, outstanding: float}> $rows */
    private function advanceSection(Collection $rows, string $subtitle, bool $items = true): array
    {
        [$rejected, $active] = $rows->partition(fn (array $row) => $row['advance']->status === Advance::STATUS_DITOLAK);
        [$paid, $open]       = $active->partition(fn (array $row) => $row['disbursed'] > 0);

        $amount  = fn (array $row) => (float) $row['advance']->amount;
        $columns = [['Tanggal', 12, 'date'], ['Pengaju', 13, 'text'], ['Project dan keterangan', 27, 'text'], ['Status', 12, 'text'], ['Diajukan', 12.5, 'money'], ['Nota', 11.5, 'soft'], ['Sisa', 12, 'soft']];
        $table   = fn (Collection $list) => $list->map(fn (array $row) => [
            $row['advance']->submission_date, $this->name($row['advance']->user),
            implode('. ', array_filter([$row['advance']->projectLabel(), $row['advance']->keterangan_advance])),
            $row['advance']->status, $amount($row), $row['realized'] ?: null, $row['outstanding'] ?: null,
        ])->values()->all();

        $tables = [
            ['title' => $active->count() . ' pengajuan advance', 'note' => 'Sisa: uang yang sudah dicairkan, belum ada notanya, dan belum dikembalikan.', 'columns' => $columns, 'rows' => $table($active), 'total' => ['Total diajukan', $active->sum($amount)]],
            ['title' => $rejected->count() . ' advance ditolak', 'note' => 'Tidak dihitung di total.', 'columns' => $columns, 'rows' => $table($rejected)],
        ];

        if ($items) {
            $notes = RealisasiItem::with('realizasi.advance.project.deal')
                ->whereHas('realizasi', fn (Builder $q) => $q->whereIn('advance_id', $active->map(fn (array $row) => $row['advance']->id)))
                ->orderBy('receipt_date')->orderBy('id')->get();

            $tables[] = [
                'title'   => $notes->count() . ' nota realisasi',
                'columns' => [['Tanggal struk', 14, 'date'], ['Advance', 32, 'text'], ['Item', 38, 'text'], ['Nominal', 16, 'money']],
                'rows'    => $notes->map(fn (RealisasiItem $item) => [
                    $item->receipt_date, "#{$item->realizasi->advance_id} " . $item->realizasi->advance?->projectLabel(),
                    implode('. ', array_filter([$item->name, $item->description])), (float) $item->subtotal,
                ])->all(),
                'total'   => ['Total nota', $notes->sum(fn (RealisasiItem $item) => (float) $item->subtotal)],
            ];
        }

        return [
            'title'    => 'Advance diajukan',
            'subtitle' => $subtitle,
            'total'    => $active->sum($amount),
            'parts'    => [
                ['label' => $paid->count() . ' advance sudah dicairkan', 'value' => $paid->sum($amount), 'note' => $this->rp($paid->sum('realized')) . ' nota masuk, ' . $this->rp($paid->sum('outstanding')) . ' belum ada notanya'],
                ['label' => $open->count() . ' advance belum dicairkan', 'value' => $open->sum($amount)],
            ],
            'bars'     => [$this->bars('Per project', $active, fn (array $row) => $row['advance']->projectLabel(), fn (array $row) => $row['disbursed'] > 0 ? [$amount($row), 0.0] : [0.0, $amount($row)])],
            'tables'   => $tables,
        ];
    }

    /** Klien digabung per perusahaan; beda titik, spasi, huruf besar, atau PT/Tbk dianggap sama. */
    private function clientBars(Collection $invoices, callable $values): array
    {
        $label = fn (Invoice $i) => ClientLabel::of(null, $i->nama_perusahaan) !== '-' ? trim($i->nama_perusahaan) : ClientLabel::invoice($i);

        return $this->bars('Per klien', $invoices, $label, $values, fn (string $name) => preg_replace('/\b(PT|CV|TBK)\b|[^A-Z0-9]/', '', strtoupper($name)) ?: $name);
    }

    /**
     * Sepuluh kelompok terbesar; sisanya dijumlahkan supaya totalnya tetap cocok.
     *
     * @param  callable(mixed): array{0: float|int, 1: float|int}  $values
     * @param  null|callable(string): string  $key
     */
    private function bars(string $title, Collection $items, callable $label, callable $values, ?callable $key = null): array
    {
        $named = $items->map(fn ($item) => ['label' => (string) ($label($item) ?: 'Tanpa keterangan'), 'values' => $values($item)]);
        $sum   = fn (Collection $group) => [$group->sum('values.0'), $group->sum('values.1')];

        $groups = $named
            ->groupBy(fn (array $row) => ' ' . ($key ? $key($row['label']) : $row['label']))
            ->map(fn (Collection $group) => ['label' => Str::limit($group->first()['label'], 60), 'values' => $sum($group)])
            ->filter(fn (array $row) => array_sum($row['values']) > 0)
            ->sortByDesc(fn (array $row) => array_sum($row['values']))
            ->values();

        if ($groups->count() > 11) {
            $rest   = $groups->slice(10);
            $groups = $groups->take(10)->push(['label' => $rest->count() . ' lainnya', 'values' => $sum($rest)]);
        }

        return ['title' => $title, 'rows' => $groups->all()];
    }

    private function work(Invoice $invoice): string
    {
        $items = $invoice->invoicesItems->pluck('item')->filter()->values();
        $kind  = ['dp' => 'DP', 'final' => 'pelunasan', 'full' => null][FinanceOverview::invoiceKind($invoice)];
        $first = $items->isEmpty() ? null : Str::limit(trim(strip_tags($items[0])), 60) . ($items->count() > 1 ? ' dan ' . ($items->count() - 1) . ' item lain' : '');

        return implode(', ', array_filter([$first, $kind]));
    }

    /** @param array<int, string> $filters */
    private function filterText(array $filters): string
    {
        return $filters ? implode(', ', $filters) : 'Semua data';
    }

    private function name(?User $user): string
    {
        return $user ? (trim("{$user->firstname} {$user->lastname}") ?: (string) $user->username) : '-';
    }

    private function day(mixed $date): string
    {
        return Carbon::parse($date)->locale('id')->translatedFormat('j M Y');
    }

    private function rp(mixed $amount): string
    {
        return 'Rp' . number_format((float) $amount, 0, ',', '.');
    }
}
