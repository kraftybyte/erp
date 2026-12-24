<?php

namespace App\Services;

use App\Enums\FinanceCategory;
use App\Models\Advance;
use App\Models\BankMutation;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PaymentAccount;
use App\Models\RealisasiItem;
use App\Models\Transaction;
use App\Models\UnprovenPayment;
use Illuminate\Support\Collection;

/**
 * Mutasi vs nota satu bulan: uang keluar di mutasi bank (menurut tanggal bank;
 * tanpa biaya bank, dikurangi sisa advance yang dikembalikan) dibanding semua
 * nota (expense + realisasi advance, menurut tanggal struk), dirinci per pengajuan sehingga jumlah selisihnya sama persis dengan selisih
 * bulan itu, dan tiap baris diberi tahu ada tidaknya di mutasi bank.
 *
 * Status mutasi: mutasi = dicocokkan ke satu transfer; advance = transfer
 * pencairan advance-nya yang ada di mutasi; kas_kecil = dibayar Kas Kecil, tidak
 * lewat bank; erp = tercatat keluar di ERP tapi belum dicocokkan ke mutasi;
 * belum = belum ada pembayaran yang dicatat.
 */
class MonthlyMatch
{
    /** Selisih di bawah ini dianggap pembulatan. */
    private const TOLERANCE = 1;

    /** @var array<int, array> mutasi per id transaksi */
    private array $byTransaction = [];

    /** @var array<int, array> mutasi per id nota (realisasi_items) */
    private array $byNota = [];

    /** @var Collection<int, int> id rekening Kas Kecil sebagai kunci */
    private Collection $boxes;

    /**
     * @return array{figures: array<string, float>, balanced: bool, uploaded: bool, differences: Collection, nota: Collection, out: Collection, in: Collection}
     */
    public function month(ReportPeriod $range): array
    {
        $this->loadMutations();

        $lines        = MoneyFlow::outLines($range);
        $transactions = $range->apply(Transaction::query()->external(), 'transaction_date')->with('paymentAccount')
            ->orderBy('transaction_date')->orderBy('id')->get();

        $isReturn = fn (Transaction $transaction) => $transaction->type === Transaction::TYPE_IN && $transaction->reference_type === 'advance_return';
        $outgoing = $transactions->filter(fn (Transaction $transaction) => $transaction->type === Transaction::TYPE_OUT || $isReturn($transaction));
        $incoming = $transactions->filter(fn (Transaction $transaction) => $transaction->type === Transaction::TYPE_IN && ! $isReturn($transaction));

        $nota        = $this->nota($lines);
        $out         = $this->out($outgoing);
        $unproven    = $this->unproven($range);
        $bank        = $this->bank($range)->concat($out->filter(fn (array $row) => $row['amount'] < 0))->concat($unproven->where('proof', 'belum'));
        $differences = $this->differences($nota, $bank);
        $sum         = fn (Collection $rows) => round((float) $rows->sum('amount'), 2);
        $open        = $unproven->where('proof', 'belum');

        $figures = [
            'nota'       => $sum($nota),
            'mutasi'     => $sum($bank),
            'difference' => round($sum($bank) - $sum($nota), 2),
            'unproven'   => $sum($open),
            'unmatched'  => $sum($nota->whereIn('status', ['erp', 'belum'])),
        ];

        return [
            'figures'     => $figures,
            'balanced'    => $differences->isEmpty(),
            'uploaded'    => $bank->contains(fn (array $row) => $row['amount'] > 0),
            'differences' => $differences,
            'nota'        => $nota,
            'out'         => $out->concat($unproven)->sortBy('date')->values(),
            'in'          => $this->in($incoming),
        ];
    }

    private function loadMutations(): void
    {
        $this->boxes = PaymentAccount::kasKecil()->pluck('id')->flip();

        // shortcut: membaca semua mutasi (nota dan mutasinya bisa beda bulan); pindahkan ke tabel tersendiri bila sudah puluhan ribu.
        foreach (BankMutation::get(['id', 'mutation_date', 'amount', 'description', 'targets']) as $mutation) {
            $summary = ['date' => $mutation->mutation_date->toDateString(), 'amount' => (float) $mutation->amount, 'description' => (string) $mutation->description];

            foreach ($mutation->targets ?? [] as $target) {
                if (! empty($target['transaction_id'])) {
                    $this->byTransaction[(int) $target['transaction_id']] = $summary;
                }

                if (($target['type'] ?? null) === 'nota') {
                    $this->byNota[(int) $target['id']] = $summary;
                }
            }
        }
    }

    private function nota(Collection $lines): Collection
    {
        $expenseIds = $lines->where('type', 'expense')->pluck('id');
        $itemIds    = $lines->where('type', 'advance')->pluck('id');
        $payments   = fn (string $type, Collection $ids) => Transaction::where('type', Transaction::TYPE_OUT)->where('reference_type', $type)
            ->whereIn('reference_id', $ids)->get(['id', 'payment_account_id', 'reference_id', 'transaction_date'])->groupBy('reference_id');

        $byExpense   = $payments(Transaction::REFERENCE_EXPENSE, $expenseIds);
        $byItem      = $payments(Transaction::REFERENCE_NOTA, $itemIds);
        $byAdvance   = $payments(Transaction::REFERENCE_ADVANCE, $lines->pluck('advance_id')->filter()->unique());
        $attachments = Expense::whereKey($expenseIds)->whereNotNull('attachment')->pluck('attachment', 'id');
        $files       = RealisasiItem::with('files')->whereKey($itemIds)->get()->mapWithKeys(fn (RealisasiItem $item) => [$item->id => $item->files->map->getUrl()->all()]);

        return $lines->map(function (array $line) use ($byExpense, $byItem, $byAdvance, $attachments, $files) {
            $expense = $line['type'] === 'expense';
            $own     = ($expense ? $byExpense : $byItem)->get($line['id'], collect());

            [$status, $mutation] = match (true) {
                ! $expense && isset($this->byNota[$line['id']]) => ['mutasi', $this->byNota[$line['id']]],
                $own->isNotEmpty()                             => $this->paid($own),
                ! $expense                                     => $this->paid($byAdvance->get($line['advance_id'], collect()), 'advance'),
                default                                        => ['belum', null],
            };

            return [
                'key'      => $expense ? "expense:{$line['id']}" : "advance:{$line['advance_id']}",
                'date'     => $line['date'],
                'label'    => $line['label'],
                'project'  => $line['project'],
                'category' => $line['category'],
                'amount'   => $line['amount'],
                'files'    => $expense
                    ? (isset($attachments[$line['id']]) ? [asset('storage/' . $attachments[$line['id']])] : [])
                    : $files->get($line['id'], []),
                'proof'    => in_array($line['category'], FinanceCategory::payroll(), true) ? 'tidak_perlu' : 'belum',
                'status'   => $status,
                'mutation' => $mutation,
            ];
        })->sortBy('date')->values();
    }

    /** @return array{0: string, 1: ?array} */
    private function paid(Collection $payments, string $matched = 'mutasi'): array
    {
        foreach ($payments as $payment) {
            if (isset($this->byTransaction[$payment->id])) {
                return [$matched, $this->byTransaction[$payment->id]];
            }
        }

        return [match (true) {
            $payments->isEmpty()                                                                       => 'belum',
            $payments->every(fn (Transaction $payment) => isset($this->boxes[$payment->payment_account_id])) => 'kas_kecil',
            default                                                                                    => 'erp',
        }, null];
    }

    /** Transaksi keluar, dan sisa advance yang dikembalikan sebagai pengurangnya. */
    private function out(Collection $transactions): Collection
    {
        $ids       = fn (string $type) => $transactions->where('reference_type', $type)->pluck('reference_id');
        $items     = RealisasiItem::with('files', 'realizasi')->whereKey($ids(Transaction::REFERENCE_NOTA))->get()->keyBy('id');
        $expenses  = Expense::whereKey($ids(Transaction::REFERENCE_EXPENSE))->get(['id', 'attachment', 'category'])->keyBy('id');
        $withNota  = RealisasiItem::query()->join('realisasi_batches', 'realisasi_batches.id', '=', 'realisasi_items.realisasi_id')
            ->whereIn('realisasi_batches.advance_id', $ids(Transaction::REFERENCE_ADVANCE))->distinct()->pluck('realisasi_batches.advance_id')->flip();
        $categories = Transaction::getCategories() + ['petty_cash' => 'Petty cash'];

        return $transactions->map(function (Transaction $transaction) use ($items, $expenses, $withNota, $categories) {
            $id   = $transaction->reference_id;
            $item = $transaction->reference_type === Transaction::REFERENCE_NOTA ? $items->get($id) : null;

            // key = pengajuan yang notanya bisa dibandingkan; selain itu jenis transaksinya.
            [$key, $files, $proof] = match (true) {
                $transaction->reference_type === Transaction::REFERENCE_EXPENSE => [
                    "expense:{$id}",
                    $expenses->get($id)?->attachment ? [asset('storage/' . $expenses[$id]->attachment)] : [],
                    in_array($expenses->get($id)?->category, FinanceCategory::payroll(), true) ? 'tidak_perlu' : 'belum',
                ],
                $item !== null                                                  => ["advance:{$item->realizasi?->advance_id}", $item->files->map->getUrl()->all(), $item->files->isNotEmpty() ? 'ada' : 'belum'],
                $transaction->reference_type === Transaction::REFERENCE_ADVANCE => ["advance:{$id}", [], isset($withNota[$id]) ? 'ada' : 'belum'],
                $transaction->reference_type === 'advance_return'               => ["advance:{$id}", [], 'tidak_perlu'],
                default                                                         => ['lain:' . ($categories[$transaction->category] ?? 'Lainnya'), [], 'tidak_perlu'],
            };

            [$status, $mutation] = $this->paid(collect([$transaction]));

            return [
                'key'      => $key,
                'date'     => $transaction->transaction_date?->toDateString(),
                'label'    => (string) $transaction->description,
                'account'  => $transaction->paymentAccount?->name ?? '-',
                'amount'   => (float) $transaction->amount * ($transaction->type === Transaction::TYPE_IN ? -1 : 1),
                'files'    => $files,
                'proof'    => $proof,
                'note'     => null,
                'status'   => $status,
                'mutation' => $mutation,
            ];
        })->values();
    }

    /** Uang keluar yang ada di mutasi tapi belum dicatat di ERP. */
    private function unproven(ReportPeriod $range): Collection
    {
        return $range->apply(UnprovenPayment::with('paymentAccount'), 'mutation_date')->get()->map(fn (UnprovenPayment $payment) => [
            'key'      => "tanpa-bukti:{$payment->id}",
            'date'     => $payment->mutation_date->toDateString(),
            'label'    => (string) $payment->description,
            'account'  => $payment->paymentAccount?->name ?? '-',
            'amount'   => (float) $payment->amount,
            'files'    => [],
            'proof'    => $payment->resolved_at ? 'tidak_perlu' : 'belum',
            'note'     => $payment->resolved_at ? "Beres: {$payment->resolved_note}" : 'Belum dicatat di ERP',
            'status'   => 'mutasi',
            'mutation' => null,
        ]);
    }

    /** Uang keluar di mutasi yang sudah dicatat, satu baris per yang dibayarnya. */
    private function bank(ReportPeriod $range): Collection
    {
        $mutations = $range->apply(BankMutation::where('direction', 'out'), 'mutation_date')->get();
        $targets   = $mutations->flatMap(fn (BankMutation $mutation) => $mutation->targets ?? []);
        $advances  = RealisasiItem::withTrashed()->with('realizasi')->whereKey($targets->where('type', 'nota')->pluck('id'))->get()
            ->mapWithKeys(fn (RealisasiItem $item) => [$item->id => $item->realizasi?->advance_id]);

        return $mutations->flatMap(fn (BankMutation $mutation) => collect($mutation->targets ?? [])
            ->reject(fn (array $target) => $target['type'] === 'bank_fee')
            ->map(fn (array $target) => [
                'key'    => match ($target['type']) {
                    'expense', 'new_expense' => "expense:{$target['id']}",
                    'advance'                => "advance:{$target['id']}",
                    'nota'                   => 'advance:' . ($target['advance_id'] ?? $advances[$target['id']] ?? ''),
                    'petty_cash'             => 'lain:Petty cash',
                    default                  => 'lain:Lainnya',
                },
                'date'   => $mutation->mutation_date->toDateString(),
                'label'  => (string) $mutation->description,
                // Satu tujuan: nominal banknya; satu transfer untuk beberapa: bagiannya masing-masing.
                'amount' => (float) (count($mutation->targets) === 1 ? $mutation->amount : $target['amount']),
            ]))->values();
    }

    private function in(Collection $transactions): Collection
    {
        $invoices = Invoice::withTrashed()->whereKey($transactions->where('reference_type', Transaction::REFERENCE_INVOICE)->pluck('reference_id'))
            ->get()->keyBy('id');

        return $transactions->map(function (Transaction $transaction) use ($invoices) {
            [$status, $mutation] = $this->paid(collect([$transaction]));

            return [
                'date'     => $transaction->transaction_date?->toDateString(),
                'invoice'  => $transaction->reference_type === Transaction::REFERENCE_INVOICE ? $invoices->get($transaction->reference_id) : null,
                'label'    => (string) $transaction->description,
                'account'  => $transaction->paymentAccount?->name ?? '-',
                'amount'   => (float) $transaction->amount,
                'status'   => $status,
                'mutation' => $mutation,
            ];
        })->values();
    }

    /**
     * Pengajuan (atau jenis transfer) yang uang keluarnya di mutasi tidak sama
     * dengan notanya bulan ini. Jumlah kolom selisih = selisih bulan itu.
     */
    private function differences(Collection $nota, Collection $bank): Collection
    {
        $notaByKey = $nota->groupBy('key');
        $outByKey  = $bank->groupBy('key');
        $keys      = $notaByKey->keys()->merge($outByKey->keys())->unique();
        $ids       = fn (string $type) => $keys->filter(fn (string $key) => str_starts_with($key, "{$type}:"))->map(fn (string $key) => (int) substr($key, strlen($type) + 1));
        $advances  = Advance::withTrashed()->with('project.deal')->whereKey($ids('advance'))->get()->keyBy('id');
        $expenses  = Expense::withTrashed()->whereKey($ids('expense'))->get()->keyBy('id');

        return $keys->map(function (string $key) use ($notaByKey, $outByKey, $advances, $expenses) {
            $notes      = $notaByKey->get($key, collect());
            $payments   = $outByKey->get($key, collect());
            $spent      = round((float) $payments->sum('amount'), 2);
            $proven     = round((float) $notes->sum('amount'), 2);
            [$type, $id] = explode(':', $key, 2);

            return [
                'key'        => $key,
                'label'      => match ($type) {
                    'advance' => trim("Advance #{$id} · " . ($advances->get((int) $id)?->projectLabel() ?? ''), ' ·'),
                    'expense' => trim("Expense #{$id} · " . ($expenses->get((int) $id)?->keterangan_expense ?? ''), ' ·'),
                    'tanpa-bukti' => $payments->first()['label'],
                    default   => $id,
                },
                'out'        => $spent,
                'nota'       => $proven,
                'difference' => round($spent - $proven, 2),
                'reason'     => match (true) {
                    $type === 'lain'                       => 'Ada di mutasi, notanya masuk lewat pengajuan masing-masing',
                    $type === 'tanpa-bukti'                => 'Ada di mutasi, belum dicatat di ERP',
                    $type === 'expense' && $payments->isEmpty() => 'Ada nota, transfernya belum ada di mutasi bulan ini',
                    $type === 'expense' && $notes->isEmpty()    => 'Ditransfer bulan ini, notanya bertanggal ' . ($expenses->get((int) $id)?->submission_date?->locale('id')->translatedFormat('j M Y') ?? 'lain'),
                    $payments->isEmpty()                   => 'Ada nota, transfernya belum ada di mutasi bulan ini',
                    $notes->isEmpty()                      => 'Ditransfer, belum ada nota bulan ini',
                    $spent > $proven                       => 'Nota kurang dari yang ditransfer',
                    default                                => 'Nota lebih besar dari yang ditransfer',
                },
                // Tanpa nota: barisnya sendiri memang dari mutasi.
                'matched'    => $notes->isEmpty() ? 1 : $notes->whereIn('status', ['mutasi', 'advance'])->count(),
                'expected'   => $notes->isEmpty() ? 1 : $notes->where('status', '!=', 'kas_kecil')->count(),
            ];
        })
            ->filter(fn (array $row) => abs($row['difference']) >= self::TOLERANCE)
            ->sortByDesc(fn (array $row) => abs($row['difference']))
            ->values();
    }
}
