<?php

/**
 * Cek kesehatan data live, hanya membaca: migrasi, Gemini, status advance,
 * quotation yang dikonversi, penomoran proforma, pelunasan yang belum
 * tertaut, dan pemakaian bot. Hanya angka, status, dan nomor dokumen; tanpa
 * nama klien.
 *
 * Dijalankan dari luar folder situs memakai kode situs itu sendiri, jadi
 * tidak perlu deploy (lihat check-db.sh):
 *   php check-db.php <folder_situs>
 *
 * CEK_DB_SKIP_GEMINI=1 melewati tes koneksi Gemini (dipakai tes).
 */

use App\Models\Advance;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Services\GeminiService;
use App\Services\Telegram\OpenAdvances;
use App\Settings\IntegrationSettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$site = rtrim($argv[1] ?? '', '/');

if ($site === '' || ! is_file("{$site}/artisan")) {
    fwrite(STDERR, "Pemakaian: php check-db.php <folder_situs>\n");
    exit(1);
}

require "{$site}/vendor/autoload.php";
$app = require "{$site}/bootstrap/app.php";
$app->make(Kernel::class)->bootstrap();

$section = function (string $title): void {
    echo "\n== {$title}\n";
};

$section('Migrasi yang belum jalan');
Artisan::call('migrate:status');
$pending = collect(explode("\n", Artisan::output()))->filter(fn ($line) => str_contains($line, 'Pending'))->map(fn ($line) => trim($line));
echo ($pending->isEmpty() ? 'Tidak ada.' : $pending->implode("\n")) . "\n";

$section('Gemini (baca struk otomatis)');
$gemini = app(GeminiService::class);
echo 'API key: ' . ($gemini->isConfigured() ? 'terisi' : 'KOSONG') . ' · model: ' . IntegrationSettings::geminiModel() . "\n";
echo 'Tes koneksi: ' . match (true) {
    getenv('CEK_DB_SKIP_GEMINI') === '1' => 'dilewati',
    ! $gemini->isConfigured()            => 'dilewati (key kosong)',
    default                              => $gemini->testConnection() ?? 'OK',
} . "\n";

$section('Advance per status');
Advance::query()->selectRaw('status, COUNT(*) AS jumlah')->groupBy('status')->orderByDesc('jumlah')->get()
    ->each(fn ($row) => print(str_pad((string) $row->status, 28) . $row->jumlah . "\n"));

$open    = Advance::whereIn('status', [Advance::STATUS_DIBAYARKAN, Advance::STATUS_REALIZED_USER])->get();
$blocked = $open->filter(fn (Advance $advance) => app(OpenAdvances::class)->blockedReason($advance))->pluck('id');
echo "Terbuka untuk realisasi: {$open->count()} · tertahan kelebihan belum disetujui: {$blocked->count()}"
    . ($blocked->isNotEmpty() ? ' (ID ' . $blocked->implode(', ') . ')' : '') . "\n";

$legacy = Advance::whereIn('status', [Advance::STATUS_REALIZING, Advance::STATUS_READY_TO_CLOSE])->pluck('id');
echo 'Status lama (Sedang di-Realisasi / Siap Diselesaikan): ' . ($legacy->isEmpty() ? 'tidak ada' : 'ID ' . $legacy->implode(', ')) . "\n";

$section('Quotation');
$converted    = Quotation::where('status', 'Converted')->get(['id', 'uuid']);
$withProforma = Invoice::where('for_type', 'quotation')->whereIn('for_id', $converted->pluck('id'))->pluck('for_id')->unique();
$orphans      = $converted->whereNotIn('id', $withProforma->all());
echo "Converted: {$converted->count()} · tanpa proforma/invoice aktif: {$orphans->count()}"
    . ($orphans->isNotEmpty() ? ' (' . $orphans->pluck('uuid')->take(20)->implode(', ') . ')' : '') . "\n";

$section('Penomoran invoice bulan ini');
$month = '/013' . now()->format('ym') . '/';
echo 'Proforma #PI aktif: ' . Invoice::where('uuid', 'like', "#PI{$month}%")->count()
    . ' · invoice #SC aktif: ' . Invoice::where('uuid', 'like', "#SC{$month}%")->count() . "\n";
echo 'Proforma dihapus (nomornya dilepas, -BATAL-): ' . Invoice::onlyTrashed()->where('uuid', 'like', '%' . Invoice::TANDA_BATAL . '%')->count()
    . ' · dihapus sebelum aturan baru (masih memegang nomor): ' . Invoice::onlyTrashed()->where('type', 'estimate')->where('uuid', 'not like', '%' . Invoice::TANDA_BATAL . '%')->count() . "\n";
echo 'Invoice yang mencatat nomor PI asalnya (proforma_uuid): ' . Invoice::whereNotNull('proforma_uuid')->count() . "\n";

$section('Pelunasan belum tertaut ke invoice DP');
$unlinked = Invoice::where('type', 'sale')->where('type_payment', 'final_payment')->whereNull('parent_invoice_id')
    ->where(fn ($query) => $query->whereNull('notes')->orWhere('notes', 'not regexp', 'DP[: ]*[0-9]+%'))
    ->get(['uuid', 'status']);
echo "{$unlinked->count()} invoice"
    . ($unlinked->isNotEmpty() ? ': ' . $unlinked->map(fn ($invoice) => "{$invoice->uuid} ({$invoice->status})")->take(20)->implode(', ') : '') . "\n";

// =====================================================================
// Jenis pembayaran: DP, full payment, pelunasan. Yang ditagih per invoice
// mengikuti Invoice::amountDue() (DP = Total × persen; pelunasan = harga
// penuh − DP), sama dengan PDF dan tombol Bayar.
// =====================================================================
$rupiah = fn ($amount) => 'Rp ' . number_format((float) $amount, 0, ',', '.');
$list   = fn ($items, int $limit = 15) => collect($items)->take($limit)->implode(', ') . (count($items) > $limit ? ', …+' . (count($items) - $limit) : '');

$section('Jenis pembayaran invoice (tanpa yang dibatalkan)');
$invoices = Invoice::with('parentInvoice')->whereIn('type', ['sale', 'estimate'])->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'cancelled'))->get();
$kind     = fn (Invoice $invoice) => match (true) {
    $invoice->dpPercentage() !== null          => 'dp',
    $invoice->type_payment === 'final_payment' => 'pelunasan',
    $invoice->type_payment === 'full_payment'  => 'full',
    default                                    => 'lain: ' . var_export($invoice->type_payment, true),
};

$invoices->groupBy(fn (Invoice $invoice) => ($invoice->type === 'estimate' ? 'proforma' : 'invoice') . ' ' . $kind($invoice))->sortKeys()
    ->each(function ($group, $key) use ($rupiah) {
        $statuses = $group->countBy(fn (Invoice $invoice) => $invoice->status ?: '-')->map(fn ($n, $status) => "{$status} {$n}")->implode(' · ');
        echo str_pad($key, 22) . str_pad($group->count() . ' dok', 9) . 'ditagih ' . str_pad($rupiah($group->sum(fn (Invoice $invoice) => $invoice->amountDue())), 18)
            . 'Total kolom ' . str_pad($rupiah($group->sum('grand_total')), 18) . "({$statuses})\n";
    });

$bad = $invoices->filter(fn (Invoice $invoice) => str_starts_with($kind($invoice), 'lain') || ($invoice->dpPercentage() !== null && ($invoice->dpPercentage() <= 0 || $invoice->dpPercentage() >= 100)));
echo 'Jenis pembayaran tidak dikenal / persen DP tidak wajar: ' . ($bad->isEmpty() ? 'tidak ada' : $list($bad->map(fn ($i) => "{$i->uuid} ({$i->type_payment})"))) . "\n";

$section('Status vs nominal (yang ditagih = amountDue)');
$due      = fn (Invoice $invoice) => round($invoice->amountDue(), 2);
$label    = fn (Invoice $invoice) => "{$invoice->uuid} [{$invoice->status}] ditagih " . $rupiah($due($invoice)) . ' dibayar ' . $rupiah($invoice->paid);
$checks   = [
    'Status paid tapi dibayar kurang dari yang ditagih' => fn (Invoice $i) => $i->status === 'paid' && (float) $i->paid < $due($i) - 1,
    'Sudah dibayar penuh tapi status belum paid'        => fn (Invoice $i) => $i->status !== 'paid' && $due($i) > 0 && (float) $i->paid >= $due($i) - 1,
    'Dibayar lebih dari yang ditagih'                   => fn (Invoice $i) => (float) $i->paid > $due($i) + 1,
    'Status partial tapi belum ada pembayaran'          => fn (Invoice $i) => $i->status === 'partial' && (float) $i->paid <= 0,
];

foreach ($checks as $title => $test) {
    $found = $invoices->filter($test);
    echo "{$title}: " . ($found->isEmpty() ? 'tidak ada' : $found->count() . "\n   " . $list($found->map($label), 10)) . "\n";
}

// Kolom paid dibandingkan dengan uang masuk di rekening + potongan pajak yang dicatat.
$received = DB::table('transactions')->where('reference_type', 'invoice')->where('type', 'in')
    ->selectRaw('reference_id, SUM(amount) AS total')->groupBy('reference_id')->pluck('total', 'reference_id');
$withheld = DB::table((new \TomatoPHP\FilamentInvoices\Models\InvoiceMeta)->getTable())->where('key', 'withholding')
    ->selectRaw('invoice_id, SUM(value) AS total')->groupBy('invoice_id')->pluck('total', 'invoice_id');
$drift    = $invoices->filter(fn (Invoice $i) => (float) $i->paid > 0 || isset($received[$i->id]))
    ->map(fn (Invoice $i) => ['invoice' => $i, 'diff' => round((float) $i->paid - (float) ($received[$i->id] ?? 0) - (float) ($withheld[$i->id] ?? 0), 2)])
    ->filter(fn ($row) => abs($row['diff']) > 1)->sortByDesc(fn ($row) => abs($row['diff']));
echo 'Kolom dibayar ≠ uang masuk di rekening + potongan: ' . ($drift->isEmpty() ? 'tidak ada' : $drift->count() . "\n   "
    . $list($drift->map(fn ($row) => "{$row['invoice']->uuid} selisih " . $rupiah($row['diff'])), 10)) . "\n";

$section('DP dan pelunasan');
$finals   = $invoices->where('type', 'sale')->where('type_payment', 'final_payment');
$children = $finals->whereNotNull('parent_invoice_id')->groupBy('parent_invoice_id');

$waiting = $invoices->where('type', 'sale')->filter(fn (Invoice $i) => $i->dpPercentage() !== null && $i->status === 'paid' && ! $children->has($i->id));
echo 'DP lunas, invoice pelunasan belum dibuat: ' . ($waiting->isEmpty() ? 'tidak ada' : $waiting->count() . ' · sisa pekerjaan ' . $rupiah($waiting->sum(fn ($i) => (float) $i->grand_total - $i->amountDue()))
    . "\n   " . $list($waiting->sortBy('date')->map(fn ($i) => "{$i->uuid} ({$i->date?->format('d/m/y')})"))) . "\n";

$unpaidDp = $finals->filter(fn (Invoice $i) => $i->parentInvoice && $i->parentInvoice->status !== 'paid');
echo 'Pelunasan dibuat padahal DP-nya belum lunas: ' . ($unpaidDp->isEmpty() ? 'tidak ada' : $list($unpaidDp->map(fn ($i) => "{$i->uuid} ← {$i->parentInvoice->uuid} [{$i->parentInvoice->status}]"))) . "\n";

$notDp = $finals->filter(fn (Invoice $i) => $i->parentInvoice && $i->parentInvoice->dpPercentage() === null);
echo 'Pelunasan tertaut ke invoice yang bukan DP: ' . ($notDp->isEmpty() ? 'tidak ada' : $list($notDp->map(fn ($i) => "{$i->uuid} ← {$i->parentInvoice->uuid} ({$i->parentInvoice->type_payment})"))) . "\n";

$changed = $finals->filter(fn (Invoice $i) => $i->parentInvoice && abs((float) $i->grand_total - (float) $i->parentInvoice->grand_total) > 1);
echo 'Total pelunasan berbeda dari total invoice DP-nya (yang ditagih memakai total pelunasan sendiri): ' . ($changed->isEmpty() ? 'tidak ada' : $changed->count() . "\n   "
    . $list($changed->map(fn ($i) => "{$i->uuid} " . $rupiah($i->grand_total) . " vs DP {$i->parentInvoice->uuid} " . $rupiah($i->parentInvoice->grand_total)), 10)) . "\n";

$twice = $children->filter(fn ($group) => $group->count() > 1);
echo 'Satu DP punya lebih dari satu pelunasan: ' . ($twice->isEmpty() ? 'tidak ada' : $list($twice->map(fn ($group) => $group->first()->parentInvoice?->uuid . ' → ' . $group->pluck('uuid')->implode(' + ')))) . "\n";

$fromNotes = $finals->filter(fn (Invoice $i) => ! $i->parent_invoice_id && $i->settledDp());
echo 'Pelunasan lama (DP dibaca dari catatan, tanpa tautan): ' . ($fromNotes->isEmpty() ? 'tidak ada' : $list($fromNotes->map(fn ($i) => "{$i->uuid} DP {$i->settledDp()['percent']}%"))) . "\n";

// Pelunasan lama: angka dari catatan dibandingkan dengan Total invoice itu sendiri,
// dan invoice DP yang kemungkinan pasangannya (deal/klien sama, nominal DP cocok)
// supaya bisa ditautkan dari ERP. Hanya nomor dokumen dan nominal.
$dps = $invoices->where('type', 'sale')->filter(fn (Invoice $i) => $i->dpPercentage() !== null);
$pairOf = function (Invoice $final) use ($dps, $children) {
    $dp      = $final->settledDp();
    $company = mb_strtolower(trim((string) $final->nama_perusahaan));

    return $dps->filter(fn (Invoice $i) => ! $children->has($i->id)
            && (($final->deal_id && $i->deal_id === $final->deal_id) || ($company !== '' && mb_strtolower(trim((string) $i->nama_perusahaan)) === $company))
            && (abs($i->amountDue() - $dp['amount']) <= 1 || abs((float) $i->grand_total - (float) $final->grand_total) <= 1))
        ->sortBy(fn (Invoice $i) => abs($i->amountDue() - $dp['amount']));
};

if ($fromNotes->isNotEmpty()) {
    echo "Rincian pelunasan lama:\n";

    foreach ($fromNotes as $final) {
        $dp    = $final->settledDp();
        $pairs = $pairOf($final);
        $off   = abs($dp['full'] - (float) $final->grand_total) > 1;

        echo "   {$final->uuid} [{$final->status}] Total " . $rupiah($final->grand_total)
            . " · catatan: DP {$dp['percent']}% " . $rupiah($dp['amount']) . ' → harga penuh ' . $rupiah($dp['full'])
            . ' · ditagih ' . $rupiah($final->amountDue()) . ' · dibayar ' . $rupiah($final->paid)
            . ($off ? ' · ⚠️ harga penuh di catatan ≠ Total' : '')
            . ' · pasangan DP: ' . ($pairs->isEmpty() ? 'tidak ketemu' : $pairs->take(3)->map(fn ($i) => "{$i->uuid} [{$i->status}] DP " . $rupiah($i->amountDue()) . ' dari ' . $rupiah($i->grand_total))->implode(' / ')) . "\n";
    }
}

// DP lunas tanpa pelunasan tertaut: apakah ada pelunasan lama yang kemungkinan miliknya.
if ($waiting->isNotEmpty()) {
    echo "DP lunas tanpa pelunasan tertaut, dicocokkan dengan pelunasan lama:\n";

    foreach ($waiting->sortBy('date') as $dpInvoice) {
        $match = $fromNotes->first(fn (Invoice $final) => $pairOf($final)->contains('id', $dpInvoice->id));
        echo "   {$dpInvoice->uuid} DP {$dpInvoice->dpPercentage()}% " . $rupiah($dpInvoice->amountDue()) . ' dari ' . $rupiah($dpInvoice->grand_total)
            . ' · dibayar ' . $rupiah($dpInvoice->paid) . ' → ' . ($match ? "kemungkinan pelunasannya {$match->uuid} [{$match->status}]" : 'pelunasan belum ada') . "\n";
    }
}

// =====================================================================
// Analytics: angka advance & expense dicocokkan dengan daftar Expense,
// daftar Advance, dan uang keluar rekening. Uang keluar menurut tanggal bon
// (tanpa yang ditolak, advance = item realisasi); pendapatan menurut tanggal bayar.
// =====================================================================
$section('Analytics: advance & expense dicocokkan');
try {
    $dashboard = new \App\Filament\Pages\AnalyticsDashboard();
    $sumBy     = fn ($rows, string $key) => $rows->groupBy($key)->map(fn ($group) => $group->count() . ' dok ' . $rupiah($group->sum('amount')))->map(fn ($text, $status) => ($status ?: '(kosong)') . " {$text}")->implode(' · ');

    foreach (['this_month' => 'Bulan ini', 'last_month' => 'Bulan lalu', 'this_year' => 'Tahun ini'] as $range => $title) {
        $dashboard->setDateRange($range);
        [$from, $to] = [$dashboard->dateFrom, $dashboard->dateTo];
        $overview    = $dashboard->getOverviewData();
        $report      = $dashboard->getSpendingReport();
        $spent       = $report['cards'][1]; // Uang keluar

        $expenses = \App\Models\Expense::whereDate('submission_date', '>=', $from)->whereDate('submission_date', '<=', $to)->get(['id', 'status', 'amount', 'paid']);
        $advances = Advance::whereDate('submission_date', '>=', $from)->whereDate('submission_date', '<=', $to)->get(['id', 'status', 'amount', 'paid']);
        $items    = DB::table('realisasi_items as i')->join('realisasi_batches as b', 'b.id', '=', 'i.realisasi_id')->join('advances as a', 'a.id', '=', 'b.advance_id')
            ->whereNull('i.deleted_at')->whereNull('b.deleted_at')->whereNull('a.deleted_at')->where('a.status', '!=', Advance::STATUS_DITOLAK)
            ->whereRaw('DATE(COALESCE(i.receipt_date, b.created_at)) BETWEEN ? AND ?', [$from, $to])
            ->selectRaw('i.subtotal, i.receipt_date IS NULL AS tanpa_bon, DATE(a.submission_date) < ? AS advance_lama', [$from])->get();
        $out      = DB::table('transactions')->where('type', 'out')->whereDate('transaction_date', '>=', $from)->whereDate('transaction_date', '<=', $to)
            ->selectRaw('reference_type, SUM(amount) AS total')->groupBy('reference_type')->pluck('total', 'reference_type');
        $returned = DB::table('transactions')->where('reference_type', 'advance_return')->whereDate('transaction_date', '>=', $from)->whereDate('transaction_date', '<=', $to)->sum('amount');

        $notRejected = $expenses->where('status', '!=', 'Ditolak');
        echo "-- {$title} ({$from} s/d {$to})\n"
            . '   Pendapatan diterima (tgl bayar invoice): ' . $rupiah($overview['revenue']['period']) . "\n"
            . '   Tab Advance & Expense (tgl bon): ' . $rupiah($spent['value']) . ' = ' . $spent['note'] . "\n"
            . "   Daftar Expense (filter tanggal): {$expenses->count()} dok " . $rupiah($expenses->sum('amount')) . ' · tanpa ditolak ' . $rupiah($notRejected->sum('amount')) . "\n"
            . '      ' . ($expenses->isEmpty() ? '-' : $sumBy($expenses, 'status')) . "\n"
            . "   Daftar Advance (tgl pengajuan): {$advances->count()} dok " . $rupiah($advances->sum('amount')) . "\n"
            . '      ' . ($advances->isEmpty() ? '-' : $sumBy($advances, 'status')) . "\n"
            . '   Item realisasi bertanggal bon di periode: ' . $items->count() . ' item ' . $rupiah($items->sum('subtotal'))
            . ' · dari advance yang diajukan sebelum periode ' . $rupiah($items->where('advance_lama', 1)->sum('subtotal'))
            . ' · tanpa tanggal bon (pakai tgl batch) ' . $rupiah($items->where('tanpa_bon', 1)->sum('subtotal')) . "\n"
            . '   Uang keluar rekening: expense ' . $rupiah($out['expense'] ?? 0) . ' · advance ' . $rupiah($out['advance'] ?? 0)
            . ' · lainnya ' . $rupiah($out->except(['expense', 'advance'])->sum()) . ' · advance dikembalikan ' . $rupiah($returned) . "\n";
    }

    // Uang masuk vs keluar per bulan tahun ini. Masuk = transaksi masuk rekening
    // menurut tanggal bayar (per jenis); keluar = expense menurut tanggal struk
    // (semua status kecuali ditolak) + item realisasi advance menurut tanggal struk.
    $year  = now()->year;
    $in    = DB::table('transactions')->where('type', 'in')->whereYear('transaction_date', $year)
        ->selectRaw("DATE_FORMAT(transaction_date, '%m') AS bulan, COALESCE(reference_type, '-') AS jenis, SUM(amount) AS total")->groupBy('bulan', 'jenis')->get();
    $exp   = DB::table('expenses')->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Ditolak'))->whereYear('submission_date', $year)
        ->selectRaw("DATE_FORMAT(submission_date, '%m') AS bulan, SUM(amount) AS total")->groupBy('bulan')->pluck('total', 'bulan');
    $adv   = DB::table('realisasi_items as i')->join('realisasi_batches as b', 'b.id', '=', 'i.realisasi_id')->join('advances as a', 'a.id', '=', 'b.advance_id')
        ->whereNull('i.deleted_at')->whereNull('b.deleted_at')->whereNull('a.deleted_at')->where('a.status', '!=', Advance::STATUS_DITOLAK)
        ->whereRaw('YEAR(COALESCE(i.receipt_date, b.created_at)) = ?', [$year])
        ->selectRaw("DATE_FORMAT(COALESCE(i.receipt_date, b.created_at), '%m') AS bulan, SUM(i.subtotal) AS total")->groupBy('bulan')->pluck('total', 'bulan');
    echo "-- Uang masuk vs keluar {$year} (masuk: tanggal bayar · keluar: tanggal struk, termasuk pending)\n";
    foreach (range(1, now()->month) as $m) {
        $key     = sprintf('%02d', $m);
        $month   = $in->where('bulan', $key);
        $invoice = (float) $month->where('jenis', 'invoice')->sum('total');
        $others  = $month->where('jenis', '!=', 'invoice')->map(fn ($r) => "{$r->jenis} " . $rupiah($r->total))->implode(', ');
        $out     = (float) ($exp[$key] ?? 0) + (float) ($adv[$key] ?? 0);
        echo "   {$year}-{$key}  masuk invoice " . $rupiah($invoice) . ($others ? " (+ lain: {$others})" : '')
            . ' · keluar ' . $rupiah($out) . ' (expense ' . $rupiah($exp[$key] ?? 0) . ', advance ' . $rupiah($adv[$key] ?? 0) . ')'
            . ' · selisih ' . $rupiah($invoice - $out) . "\n";
    }

    // Kualitas data, sepanjang waktu.
    $expenseItems = DB::table('item_expenses')->selectRaw('expense_id, SUM(quantity * price) AS total')->groupBy('expense_id')->pluck('total', 'expense_id');
    $allExpenses  = \App\Models\Expense::get(['id', 'status', 'amount', 'paid', 'submission_date', 'created_at']);
    $itemDiff     = $allExpenses->filter(fn ($e) => isset($expenseItems[$e->id]) && abs((float) $expenseItems[$e->id] - (float) $e->amount) > 1);
    echo "-- Kualitas data\n";
    echo '   Expense: total item ≠ nominal: ' . ($itemDiff->isEmpty() ? 'tidak ada' : $itemDiff->count() . ' (ID ' . $itemDiff->pluck('id')->take(15)->implode(', ') . ')') . "\n";
    $paidDiff = $allExpenses->filter(fn ($e) => in_array($e->status, ['Dibayarkan', 'Selesai'], true) && (float) $e->paid > 0 && abs((float) $e->paid - (float) $e->amount) > 1);
    echo '   Expense lunas, dibayar ≠ nominal: ' . ($paidDiff->isEmpty() ? 'tidak ada' : $paidDiff->count() . ' (ID ' . $paidDiff->pluck('id')->take(15)->implode(', ') . ')') . "\n";
    $future = $allExpenses->filter(fn ($e) => $e->submission_date && $e->submission_date->gt(today()));
    echo '   Expense bertanggal bon di masa depan: ' . ($future->isEmpty() ? 'tidak ada' : 'ID ' . $future->pluck('id')->implode(', ')) . "\n";
    $late = $allExpenses->filter(fn ($e) => $e->submission_date && $e->created_at && $e->submission_date->lt($e->created_at->copy()->subDays(60)));
    echo '   Expense dicatat > 60 hari setelah tanggal bon: ' . ($late->isEmpty() ? 'tidak ada' : $late->count() . ' (ID ' . $late->pluck('id')->take(15)->implode(', ') . ')') . "\n";

    foreach (['expense' => \App\Models\Expense::class, 'advance' => Advance::class] as $type => $model) {
        $cash  = DB::table('transactions')->where('type', 'out')->where('reference_type', $type)->selectRaw('reference_id, SUM(amount) AS total')->groupBy('reference_id')->pluck('total', 'reference_id');
        // Nota yang dipotong dari Kas Kecil juga membayar advance-nya.
        if ($type === 'advance') {
            DB::table('transactions as t')->join('realisasi_items as i', 'i.id', '=', 't.reference_id')->join('realisasi_batches as b', 'b.id', '=', 'i.realisasi_id')
                ->where('t.reference_type', 'nota')->selectRaw('b.advance_id, SUM(t.amount) AS total')->groupBy('b.advance_id')->pluck('total', 'advance_id')
                ->each(fn ($total, $id) => $cash[$id] = (float) ($cash[$id] ?? 0) + (float) $total);
        }
        $drift = $model::where('paid', '>', 0)->get(['id', 'paid'])->concat($model::whereIn('id', $cash->keys())->where(fn ($q) => $q->whereNull('paid')->orWhere('paid', '<=', 0))->get(['id', 'paid']))
            ->filter(fn ($row) => abs((float) $row->paid - (float) ($cash[$row->id] ?? 0)) > 1);
        echo "   " . ucfirst($type) . ': kolom dibayar ≠ uang keluar rekening: ' . ($drift->isEmpty() ? 'tidak ada' : $drift->count() . ' · selisih ' . $rupiah($drift->sum(fn ($row) => (float) $row->paid - (float) ($cash[$row->id] ?? 0)))
            . ' (ID ' . $drift->pluck('id')->take(15)->implode(', ') . ')') . "\n";

        // Rincian advance yang selisih: nominal, kolom dibayar, dan tiap transaksi keluarnya.
        if ($type === 'advance') {
            foreach ($drift->take(10) as $row) {
                $advance = Advance::find($row->id, ['id', 'amount', 'paid', 'status', 'pay_parallel', 'submission_date']);
                $txs     = DB::table('transactions')->where('type', 'out')->where('reference_type', 'advance')->where('reference_id', $row->id)->orderBy('transaction_date')
                    ->get(['id', 'transaction_date', 'amount', 'created_at'])
                    ->map(fn ($t) => "#{$t->id} " . substr((string) $t->transaction_date, 0, 10) . ' ' . $rupiah($t->amount) . ' (dicatat ' . substr((string) $t->created_at, 0, 16) . ')');
                echo "      ID {$advance->id} [{$advance->status}" . ($advance->pay_parallel ? ', paralel' : '') . '] diajukan ' . $advance->submission_date?->format('Y-m-d') . ' nominal ' . $rupiah($advance->amount)
                    . ' · kolom dibayar ' . $rupiah($advance->paid) . ' · transaksi: ' . ($txs->isEmpty() ? '-' : $txs->implode('; ')) . "\n";
            }
        }
    }

    // Advance sepanjang waktu: dicairkan = direalisasi + dikembalikan + belum dilaporkan − kelebihan.
    $finance = app(\App\Services\FinanceOverview::class);
    $adv     = $finance->advances();
    $open    = $finance->openAdvances();
    $cashOut = DB::table('transactions')->where('type', 'out')->whereIn('reference_type', ['advance', 'nota'])->sum('amount');
    $done    = $open->filter(fn (array $row) => $row['disbursed'] > 0 && $row['outstanding'] <= 1);
    echo '   Advance sepanjang waktu: dicairkan ' . $rupiah($adv['disbursed']['amount']) . ' · uang keluar rekening ' . $rupiah($cashOut) . ' · direalisasi ' . $rupiah($adv['realized'])
        . ' · dikembalikan ' . $rupiah($adv['returned']) . ' · belum dilaporkan ' . $rupiah($adv['outstanding']['amount']) . " ({$adv['outstanding']['count']} advance)"
        . ' · kelebihan ' . $rupiah($adv['overrun']['amount']) . " ({$adv['overrun']['count']} advance)\n";
    echo '   Advance belum Selesai padahal sudah habis dilaporkan: ' . ($done->isEmpty() ? 'tidak ada' : $done->count() . ' (ID ' . $done->pluck('advance.id')->take(20)->implode(', ') . ')') . "\n";

    $orphanItems = DB::table('realisasi_items as i')->join('realisasi_batches as b', 'b.id', '=', 'i.realisasi_id')->join('advances as a', 'a.id', '=', 'b.advance_id')
        ->whereNull('i.deleted_at')->whereNull('b.deleted_at')->whereNull('a.deleted_at')->whereIn('a.status', [Advance::STATUS_PENDING, Advance::STATUS_DISETUJUI, Advance::STATUS_DITOLAK])
        ->selectRaw('a.status, COUNT(*) AS n, SUM(i.subtotal) AS total')->groupBy('a.status')->get();
    echo '   Item realisasi pada advance Pending/Disetujui/Ditolak: ' . ($orphanItems->isEmpty() ? 'tidak ada' : $orphanItems->map(fn ($r) => "{$r->status} {$r->n} item " . $rupiah($r->total))->implode(' · ')) . "\n";
    $odd = DB::table('realisasi_items as i')->join('realisasi_batches as b', 'b.id', '=', 'i.realisasi_id')->join('advances as a', 'a.id', '=', 'b.advance_id')
        ->whereNull('i.deleted_at')->whereNull('b.deleted_at')->whereNull('a.deleted_at')->whereNotNull('i.receipt_date')
        ->where(fn ($q) => $q->where('i.receipt_date', '>', today()->toDateString())->orWhereRaw('i.receipt_date < DATE_SUB(DATE(a.submission_date), INTERVAL 60 DAY)'))
        ->pluck('b.advance_id')->unique();
    echo '   Item realisasi bertanggal bon aneh (masa depan / > 60 hari sebelum advance diajukan): ' . ($odd->isEmpty() ? 'tidak ada' : 'advance ID ' . $odd->take(15)->implode(', ')) . "\n";
} catch (\Throwable $e) {
    echo 'Gagal dihitung: ' . $e->getMessage() . "\n";
}

$section('Pemakaian bot 7 hari terakhir (struk tercatat)');
$rows = DB::table('telegram_receipts')
    ->where('created_at', '>=', now()->subDays(7)->startOfDay())
    ->selectRaw("DATE(created_at) AS hari, SUM(scope = 'pengajuan') AS pengajuan, SUM(scope LIKE 'realisasi:%') AS realisasi")
    ->groupBy('hari')->orderBy('hari')->get();
echo ($rows->isEmpty() ? 'Belum ada.' : $rows->map(fn ($row) => "{$row->hari}  pengajuan {$row->pengajuan} · realisasi {$row->realisasi}")->implode("\n")) . "\n";

$section('Mutasi rekening dari bot (/mutasi)');
echo \Illuminate\Support\Facades\Schema::hasTable('bank_mutations')
    ? DB::table('bank_mutations')->count() . ' mutasi tercatat · terakhir: ' . (DB::table('bank_mutations')->max('created_at') ?? '-') . "\n"
    : "Tabel belum ada (belum deploy).\n";

$section('Antrean job (queue)');
echo 'Koneksi: ' . config('queue.default')
    . (\Illuminate\Support\Facades\Schema::hasTable('jobs') ? ' · menunggu: ' . DB::table('jobs')->count() . ' (terlama: ' . (($oldest = DB::table('jobs')->min('created_at')) ? date('Y-m-d H:i', (int) $oldest) : '-') . ')' : '')
    . (\Illuminate\Support\Facades\Schema::hasTable('failed_jobs') ? ' · gagal: ' . DB::table('failed_jobs')->count() : '') . "\n";

$section('Gemini 7 hari terakhir');
echo \Illuminate\Support\Facades\Schema::hasTable('ai_usages')
    ? DB::table('ai_usages')->where('date', '>=', today()->subDays(7)->toDateString())->orderBy('date')->get()
        ->map(fn ($row) => "{$row->date}  {$row->calls} panggilan · {$row->failures} gagal · " . number_format($row->input_tokens + $row->output_tokens, 0, ',', '.') . ' token')
        ->whenEmpty(fn ($rows) => collect(['Belum tercatat.']))->implode("\n") . "\n"
    : "Tabel belum ada (belum deploy).\n";

// Fakta asisten keuangan (/analisa) dihitung di server, tanpa AI: memastikan
// semua kolom yang dipakai ada di database produksi.
$section('Asisten keuangan (/analisa, tanpa AI)');
if (class_exists(\App\Services\FinanceAdvisor::class)) {
    try {
        $facts    = app(\App\Services\MetricsEngine::class)->generateSnapshot();
        $findings = app(\App\Services\FinanceAdvisor::class)->findings($facts);
        echo 'Status: ' . \App\Services\FinanceAdvisor::status($findings) . ' · temuan: '
            . (collect($findings)->map(fn ($f) => "{$f['key']} ({$f['level']})")->implode(', ') ?: 'tidak ada') . "\n"
            . 'Kas ' . $facts['period']['label'] . ': masuk ' . $rupiah($facts['cash']['in']) . ' · keluar ' . $rupiah($facts['cash']['out'])
            . ' · saldo ' . $rupiah($facts['cash']['balance']) . "\n"
            . 'Piutang ' . $rupiah($facts['receivables']['total']['amount']) . ' · lewat jatuh tempo ' . $rupiah($facts['receivables']['overdue']['amount'])
            . ' · pelunasan belum ditagih ' . $rupiah($facts['dp_unbilled']['amount']) . "\n";
    } catch (\Throwable $e) {
        echo 'GAGAL: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
} else {
    echo "Belum di-deploy.\n";
}

// Bahan pencocokan uang keluar dari e-statement (gaji, petty cash, nota project).
$section('Uang keluar Sep–Nov 2026: cara tercatat di ERP');
[$from, $to] = ['2026-09-01', '2026-11-30'];
echo "Expense per kategori/status (tanggal bon {$from}..{$to}):\n";
DB::table('expenses')->whereNull('deleted_at')->whereBetween('submission_date', [$from, $to])
    ->selectRaw('category, status, COUNT(*) n, SUM(amount) total')->groupBy('category', 'status')->orderByDesc('total')->get()
    ->each(fn ($r) => print("   {$r->category} [{$r->status}] {$r->n}× {$rupiah($r->total)}\n"));
echo "Expense per orang:\n";
DB::table('expenses')->join('users', 'users.id', '=', 'expenses.user_id')->whereNull('expenses.deleted_at')->whereBetween('submission_date', [$from, $to])
    ->selectRaw("CONCAT(users.firstname, ' ', users.lastname) name, COUNT(*) n, SUM(expenses.amount) total")->groupBy('users.id', 'users.firstname', 'users.lastname')->orderByDesc('total')->limit(15)->get()
    ->each(fn ($r) => print("   {$r->name}: {$r->n}× {$rupiah($r->total)}\n"));
echo "Advance per orang (diajukan {$from}..{$to}; paralel = petty cash):\n";
DB::table('advances')->join('users', 'users.id', '=', 'advances.user_id')->whereNull('advances.deleted_at')->whereBetween('advances.submission_date', [$from, $to])
    ->selectRaw("CONCAT(users.firstname, ' ', users.lastname) name, COUNT(*) n, SUM(advances.amount) total, SUM(advances.pay_parallel) paralel, COUNT(DISTINCT advances.project_id) projects, GROUP_CONCAT(DISTINCT advances.status) statuses")
    ->groupBy('users.id', 'users.firstname', 'users.lastname')->orderByDesc('total')->limit(15)->get()
    ->each(fn ($r) => print("   {$r->name}: {$r->n}× {$rupiah($r->total)} · paralel {$r->paralel} · {$r->projects} project · {$r->statuses}\n"));
echo "Nota realisasi per pemegang advance (tanggal struk {$from}..{$to}):\n";
DB::table('realisasi_items')->join('realisasi_batches', 'realisasi_batches.id', '=', 'realisasi_items.realisasi_id')->join('advances', 'advances.id', '=', 'realisasi_batches.advance_id')
    ->join('users', 'users.id', '=', 'advances.user_id')->whereNull('advances.deleted_at')->whereBetween('realisasi_items.receipt_date', [$from, $to])
    ->selectRaw("CONCAT(users.firstname, ' ', users.lastname) name, COUNT(*) n, SUM(realisasi_items.subtotal) total, COUNT(DISTINCT advances.id) advances")->groupBy('users.id', 'users.firstname', 'users.lastname')->orderByDesc('total')->limit(15)->get()
    ->each(fn ($r) => print("   {$r->name}: {$r->n} nota {$rupiah($r->total)} di {$r->advances} advance\n"));
echo 'Nota realisasi tanpa tanggal struk: ' . DB::table('realisasi_items')->whereNull('receipt_date')->count() . "\n";
echo "Uang keluar tercatat di rekening per jenis ({$from}..{$to}):\n";
DB::table('transactions')->where('type', 'out')->whereBetween('transaction_date', [$from, $to])
    ->selectRaw("COALESCE(reference_type, '-') ref, COALESCE(category, '-') cat, COUNT(*) n, SUM(amount) total")->groupBy('ref', 'cat')->orderByDesc('total')->get()
    ->each(fn ($r) => print("   {$r->ref} / {$r->cat}: {$r->n}× {$rupiah($r->total)}\n"));
echo 'Slip gaji: ' . (\Illuminate\Support\Facades\Schema::hasTable('payslips')
    ? DB::table('payslips')->selectRaw('period, status, COUNT(*) n, SUM(net) total')->groupBy('period', 'status')->orderBy('period')->get()
        ->map(fn ($r) => "{$r->period} {$r->status} {$r->n}× {$rupiah($r->total)}")->whenEmpty(fn ($c) => collect(['belum ada']))->implode(' · ')
    : 'tabel belum ada') . "\n";
echo 'Karyawan dengan komponen gaji: ' . (\Illuminate\Support\Facades\Schema::hasTable('payroll_components') ? DB::table('payroll_components')->distinct()->count('user_id') : '-')
    . ' · user aktif: ' . DB::table('users')->count() . "\n";
echo 'Advance paralel (petty cash) aktif: ' . DB::table('advances')->whereNull('deleted_at')->where('pay_parallel', true)->count()
    . ' · project: ' . DB::table('projects')->count() . "\n";
