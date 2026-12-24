<?php

namespace App\Services;

use App\Enums\FinanceCategory;
use App\Exceptions\PayoutException;
use App\Models\Advance;
use App\Models\BankMutation;
use App\Models\Expense;
use App\Models\PaymentAccount;
use App\Models\Realisasi;
use App\Models\RealisasiItem;
use App\Models\Transaction;
use App\Models\UnprovenPayment;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Kas Kecil: rekening jenis kas_kecil, satu per pemegang petty cash.
 *
 * Transfer petty cash dari rekening bank dicatat sebagai pindah uang: keluar
 * dari bank (kategori petty_cash) dan masuk ke Kas Kecil (reference
 * transfer → transaksi keluar asalnya). Pindah uang bukan pemasukan maupun
 * pengeluaran; yang dihitung pengeluaran adalah nota yang dibayar dari Kas Kecil.
 */
class KasKecil
{
    /**
     * Kas Kecil aktif, yang namanya tertulis di berita transfer lebih dulu.
     *
     * @return Collection<int, array{account: PaymentAccount, named: bool}>
     */
    public static function forTransfer(string $description): Collection
    {
        $text = mb_strtoupper($description);

        return PaymentAccount::active()->kasKecil()->orderBy('name')->get()
            ->map(fn (PaymentAccount $box) => ['account' => $box, 'named' => self::names($box, $text)])
            ->sortByDesc('named')
            ->values();
    }

    /**
     * Catat masuknya transfer petty cash $out (keluar dari rekening bank) ke Kas Kecil $box.
     */
    public static function receive(PaymentAccount $box, Transaction $out, ?User $by = null): Transaction
    {
        $in = Transaction::create([
            'payment_account_id' => $box->id,
            'created_by'         => $by?->id ?? $out->created_by,
            'type'               => Transaction::TYPE_IN,
            'category'           => 'petty_cash',
            'amount'             => $out->amount,
            'reference_type'     => Transaction::REFERENCE_TRANSFER,
            'reference_id'       => $out->id,
            'transaction_date'   => $out->transaction_date,
            'description'        => 'Petty cash dari ' . ($out->paymentAccount?->name ?? 'rekening') . ': ' . $out->description,
        ]);

        $box->syncBalanceFromTransactions();

        return $in;
    }

    /**
     * Petty cash keluar dari rekening bank yang belum masuk Kas Kecil mana pun
     * (dicatat sebelum Kas Kecil dibuat).
     */
    public static function unclaimed(): Builder
    {
        return Transaction::query()
            ->where('type', Transaction::TYPE_OUT)
            ->where('category', 'petty_cash')
            ->whereNotIn('payment_account_id', PaymentAccount::kasKecil()->select('id'))
            ->whereNotIn('id', self::transferSources());
    }

    /**
     * Masukkan petty cash lama ($ids, dari unclaimed()) ke Kas Kecil $box.
     * Hanya saat Finance menekan tombolnya; transaksi bank-nya tidak diubah.
     *
     * @param  array<int, int>  $ids
     */
    public static function claim(PaymentAccount $box, array $ids, User $by): int
    {
        return DB::transaction(function () use ($box, $ids, $by) {
            $outs = self::unclaimed()->whereKey($ids)->lockForUpdate()->get();

            $outs->each(fn (Transaction $out) => self::receive($box, $out, $by));

            return $outs->count();
        });
    }

    /** Id transaksi keluar yang sudah dipindah ke Kas Kecil. */
    public static function transferSources(): \Illuminate\Database\Query\Builder
    {
        return DB::table('transactions')
            ->where('reference_type', Transaction::REFERENCE_TRANSFER)
            ->whereNotNull('reference_id')
            ->select('reference_id');
    }

    // =================================================================
    // Nota memotong Kas Kecil (Settings → General → Persetujuan)
    // =================================================================

    public static function enabled(): bool
    {
        try {
            return (bool) app(GeneralSettings::class)->kas_kecil_nota;
        } catch (MissingSettings) {
            return false; // Setting belum dimigrasi: Finance membayar lewat tombol Bayar.
        }
    }

    /** Rekening bank yang dipotong langsung oleh nota, tanpa Kas Kecil; null = memakai Kas Kecil. */
    public static function bankAccount(): ?PaymentAccount
    {
        if (! self::enabled()) {
            return null;
        }

        try {
            return PaymentAccount::active()->notKasKecil()->find((int) app(GeneralSettings::class)->nota_account_id);
        } catch (MissingSettings) {
            return null;
        }
    }

    /** Rekening yang dipotong nota: Kas Kecil atau rekening bank dari setting (kolom kas_kecil_id menyimpan keduanya). */
    public static function find(mixed $id): ?PaymentAccount
    {
        return $id ? PaymentAccount::find((int) $id) : null;
    }

    /** @return array<int, string> pilihan untuk form */
    public static function options(): array
    {
        return collect([self::bankAccount()])->filter()
            ->concat(PaymentAccount::active()->kasKecil()->orderBy('name')->get())
            ->mapWithKeys(fn (PaymentAccount $box) => [$box->id => "{$box->name} ({$box->getFormattedBalance()})"])->all();
    }

    /**
     * Rekening bank dari setting, atau Kas Kecil bawaan untuk nota $user: satu-satunya yang aktif, atau yang
     * nama pemegangnya sama. Null (dan Finance memilih) bila tidak pasti atau
     * settingnya mati; gaji dan honor dibayar lewat transfer bank.
     */
    public static function defaultFor(?User $user, ?string $category = null): ?PaymentAccount
    {
        if ($bank = self::bankAccount()) {
            return $bank;
        }

        if (! self::enabled() || in_array($category, FinanceCategory::payroll(), true)) {
            return null;
        }

        $boxes = PaymentAccount::active()->kasKecil()->get();

        if ($boxes->count() > 1) {
            $name  = mb_strtoupper(trim("{$user?->firstname} {$user?->lastname}"));
            $boxes = $boxes->filter(fn (PaymentAccount $box) => self::names($box, $name));
        }

        return $boxes->count() === 1 ? $boxes->first() : null;
    }

    /**
     * Item realisasi yang sudah dipotong dari Kas Kecil.
     *
     * @param  array<int, int>  $itemIds
     * @return array<int, int>  [id item => id transaksi]
     */
    public static function cuts(array $itemIds): array
    {
        return Transaction::where('reference_type', Transaction::REFERENCE_NOTA)->whereIn('reference_id', $itemIds)->pluck('id', 'reference_id')->all();
    }

    /**
     * Samakan potongan Kas Kecil dengan nota advance ini: satu transaksi keluar
     * per nota pada tanggal struknya (tanpa tanggal: tanggal batch dikirim), dan
     * paid advance ikut. Dipanggil setiap kali notanya ditambah, diubah, atau dihapus.
     *
     * Plafon tidak membatasi selama settingnya menyala (Advance::overrunCleared).
     * Nota yang sudah tertutup pembayaran lain
     * tidak dipotong; yang sudah dipotong tidak ditarik lagi kecuali nominalnya naik.
     *
     * @param  bool  $release  kembalikan semua potongannya (advance dihapus)
     */
    public static function syncAdvance(Advance $advance, bool $release = false): void
    {
        DB::transaction(function () use ($advance, $release) {
            $fresh   = Advance::withTrashed()->lockForUpdate()->find($advance->getKey());
            $bank    = self::bankAccount();
            $batches = DB::table('realisasi_batches')->where('advance_id', $advance->getKey())->select('id');
            $cut     = Transaction::where('reference_type', Transaction::REFERENCE_NOTA)
                ->whereIn('reference_id', DB::table('realisasi_items')->whereIn('realisasi_id', $batches)->select('id'))
                ->get()->keyBy('reference_id')->toBase(); // toBase: except() koleksi Eloquent memakai id model, bukan kuncinya

            $items = ! $fresh || $release || $fresh->trashed() || $fresh->status === Advance::STATUS_DITOLAK
                ? collect()
                : RealisasiItem::with('realizasi')
                    ->whereHas('realizasi', fn ($query) => $query->where('advance_id', $fresh->id))
                    ->when($fresh->paysParallel(), fn ($query) => $query
                        ->where(fn ($query) => $query->whereNotNull('bank_account_id')->orWhereHas('realizasi', fn ($batch) => $batch->whereNotNull('kas_kecil_id'))))
                    // Dibayar di depan: hanya kelebihannya yang dipotong, dan hanya dari rekening bank di setting.
                    ->when(! $fresh->paysParallel() && ! $bank, fn ($query) => $query->whereIn('id', $cut->keys()))
                    ->orderBy('id')->get();

            if (! $fresh || ($items->isEmpty() && $cut->isEmpty())) {
                return;
            }

            $other = round((float) $fresh->paid - (float) $cut->sum('amount'), 2);
            $take  = self::shares($fresh, $items, $cut, $other);
            $kept  = $items->filter(fn (RealisasiItem $item) => ($take[$item->id] ?? 0) > 0);

            $accounts = $cut->pluck('payment_account_id');

            foreach ($kept as $item) {
                $transaction = $cut->get($item->id) ?? new Transaction([
                    'created_by'     => auth()->id() ?? $item->realizasi->uploaded_by,
                    'type'           => Transaction::TYPE_OUT,
                    'category'       => 'operational',
                    'reference_type' => Transaction::REFERENCE_NOTA,
                    'reference_id'   => $item->id,
                ]);

                $transaction->fill([
                    'payment_account_id' => $item->bank_account_id ?? $item->realizasi->kas_kecil_id ?? $transaction->payment_account_id ?? $bank->id,
                    'amount'             => $take[$item->id],
                    'transaction_date'   => ($item->receipt_date ?? $item->realizasi->created_at)->toDateString(),
                    'transaction_time'   => $item->receipt_date ? $item->receipt_time : null,
                    'description'        => "Nota advance #{$fresh->id}: {$item->name}",
                ])->save();

                $accounts->push($transaction->payment_account_id);
            }

            $cut->except($kept->pluck('id')->all())->each(function (Transaction $transaction) {
                self::releaseMutation($transaction);
                $transaction->delete();
            });
            self::syncBalances($accounts);

            $paid  = round($other + array_sum($take), 2);
            $first = Transaction::where('type', Transaction::TYPE_OUT)
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('reference_type', Transaction::REFERENCE_ADVANCE)->where('reference_id', $fresh->id))
                    ->orWhere(fn ($query) => $query->where('reference_type', Transaction::REFERENCE_NOTA)->whereIn('reference_id', $kept->pluck('id'))))
                ->min('transaction_date');

            $fresh->updateQuietly($paid > 0 ? [
                'paid'               => $paid,
                'paid_at'            => $first ?? $fresh->paid_at,
                'paid_by'            => $fresh->paid_by ?? auth()->id(),
                'payment_account_id' => $fresh->payment_account_id ?? $kept->first()?->bank_account_id ?? $kept->first()?->realizasi->kas_kecil_id,
            ] : ['paid' => 0, 'paid_at' => null, 'paid_by' => null, 'payment_account_id' => null]);
        });

        if (! $release) {
            $advance->refresh();
        }
    }

    /**
     * Berapa yang dipotong per nota. Yang sudah dipotong didahulukan dan tidak
     * ditarik; sisanya dibagikan ke nota terbaru, sebagian bila perlu, sampai
     * semua realisasi terbayar. Setting mati: hanya nota utuh dalam plafon.
     *
     * @return array<int, float> [id item => nominal]
     */
    private static function shares(Advance $advance, Collection $items, Collection $cut, float $other): array
    {
        $realized = $advance->realizedTotal();
        $upfront  = ! $advance->paysParallel();
        $cleared  = $advance->overrunCleared();
        // Dibayar di depan: transaksi pembayarannya bisa lebih besar dari kolom paid.
        $covered  = $upfront
            ? max($other, (float) Transaction::where('reference_type', Transaction::REFERENCE_ADVANCE)->where('reference_id', $advance->id)->where('type', Transaction::TYPE_OUT)->sum('amount'))
            : $other;
        $need     = $realized - $covered;
        $room     = min(AdvanceParallel::cap($advance), $realized) - $covered;
        $take     = [];

        foreach ($items->filter(fn (RealisasiItem $item) => isset($cut[$item->id])) as $item) {
            $amount = min((float) $item->subtotal, (float) $cut[$item->id]->amount);
            $take[$item->id] = $amount = round(max($upfront ? min($amount, $need) : $amount, 0), 2);
            $need -= $amount;
            $room -= $amount;
        }

        foreach ($cleared ? $items->sortByDesc('id') : $items as $item) {
            $rest = round((float) $item->subtotal - ($take[$item->id] ?? 0), 2);
            $more = $rest < $room + RealisasiService::EXACT_MATCH_TOLERANCE ? $rest : ($cleared && $room >= RealisasiService::EXACT_MATCH_TOLERANCE ? round($room, 2) : 0);

            if ($more > 0 && ($room > 0 || ! $upfront)) {
                $take[$item->id] = round(($take[$item->id] ?? 0) + $more, 2);
                $room -= $more;
            }
        }

        return $take;
    }

    /**
     * Setting baru dinyalakan: advance berjalan yang dibayar di depan dan
     * notanya sudah melebihi pembayarannya, kelebihannya langsung dipotong.
     */
    public static function syncUpfront(): int
    {
        if (! self::bankAccount()) {
            return 0;
        }

        return Advance::whereIn('status', AdvanceParallel::REALIZING)
            ->where(fn (Builder $query) => $query->whereNull('pay_parallel')->orWhere('pay_parallel', false))
            ->get()
            ->filter(function (Advance $advance) {
                $paid = (float) $advance->paid;
                self::syncAdvance($advance);

                return (float) $advance->paid > $paid;
            })
            ->count();
    }

    /**
     * Expense kantor dengan Kas Kecil: begitu Disetujui dan notanya ada, dibayar
     * dari Kas Kecil pada tanggal struknya. Nominal, tanggal, atau Kas Kecil yang
     * diubah ikut ke transaksinya; dihapus, ditolak, atau dilepas dari Kas Kecil
     * mengembalikan uangnya.
     */
    public static function syncExpense(Expense $expense, bool $release = false): void
    {
        DB::transaction(function () use ($expense, $release) {
            $fresh = Expense::withTrashed()->lockForUpdate()->find($expense->getKey());

            if (! $fresh) {
                return;
            }

            $box     = self::find($fresh->kas_kecil_id);
            // Dilepas atau dipindah: pembayarannya masih di rekening yang lama.
            $payment = self::expensePayment($fresh, $expense->wasChanged('kas_kecil_id') ? $expense->getOriginal('kas_kecil_id') : null);
            $gone    = $release || ! $box || $fresh->trashed() || $fresh->status === 'Ditolak';

            if (! $payment) {
                if (! $gone && $fresh->status === 'Disetujui' && filled($fresh->attachment) && (float) $fresh->amount > 0) {
                    app(Payout::class)->expense($fresh, (float) $fresh->amount, $box, auth()->user() ?? $fresh->approvedBy, ['time' => $fresh->receipt_time], $fresh->submission_date);
                }

                return;
            }

            $accounts = collect([$payment->payment_account_id]);

            if ($gone) {
                $payment->delete();
                $fresh->updateQuietly(['paid' => null, 'paid_by' => null, 'payment_account_id' => null]
                    + ($fresh->status === 'Ditolak' ? [] : ['status' => 'Disetujui']));
            } else {
                // Hanya yang diubah: pembayaran sebagian dan tanggal bayar yang dikoreksi Finance tetap.
                $payment->update(['payment_account_id' => $box->id]
                    + ($expense->wasChanged('amount') ? ['amount' => $fresh->amount] : [])
                    + ($expense->wasChanged(['submission_date', 'receipt_time']) ? ['transaction_date' => $fresh->submission_date->toDateString(), 'transaction_time' => $fresh->receipt_time] : []));
                $fresh->updateQuietly(['paid' => $payment->amount, 'payment_account_id' => $box->id]);
                $accounts->push($box->id);
            }

            self::syncBalances($accounts);
        });

        if (! $release) {
            $expense->refresh();
        }
    }

    /** Nota yang uang keluarnya dicatat per nota: advance hanya plafon, bukan dibayar di depan. */
    public static function tracks(RealisasiItem $item): bool
    {
        return (bool) $item->realizasi?->advance?->paysParallel()
            && ($item->bank_account_id || $item->realizasi->kas_kecil_id || self::enabled());
    }

    /**
     * Mutasi bank menunjukkan nota ini dibayar langsung dari $bank: potongannya
     * pindah dari Kas Kecil (atau dicatat baru) ke rekening itu, pada tanggal nota.
     * Null bila nota ini sudah tertutup pembayaran advance sebelumnya, sehingga
     * tidak ada uang keluar yang perlu dicatat lagi.
     *
     * @throws PayoutException
     */
    public static function notaFromBank(RealisasiItem $item, PaymentAccount $bank): ?int
    {
        $advance = $item->realizasi->advance;

        $item->update(['bank_account_id' => $bank->id]);
        self::syncAdvance($advance);

        if ($id = self::cuts([$item->id])[$item->id] ?? null) {
            return $id;
        }

        if (! $advance->overrunCleared() && $advance->realizedTotal() - $advance->realisasiBasis() >= RealisasiService::EXACT_MATCH_TOLERANCE) {
            throw new PayoutException("Nota ini melewati plafon advance #{$advance->id}. Setujui kelebihannya dulu, lalu cocokkan lagi.");
        }

        $item->update(['bank_account_id' => null]);

        return null;
    }

    /**
     * Sama untuk expense yang sudah memotong Kas Kecil: pembayarannya pindah ke $bank, tanggalnya tetap.
     *
     * @throws PayoutException
     */
    public static function expenseFromBank(Expense $expense, PaymentAccount $bank, string $reference): void
    {
        DB::transaction(function () use ($expense, $bank, $reference) {
            $fresh   = Expense::lockForUpdate()->findOrFail($expense->getKey());
            $payment = self::expensePayment($fresh)
                ?? throw new PayoutException("Expense #{$fresh->id} tidak lagi dibayar dari Kas Kecil. Cocokkan ulang mutasinya.");
            $box     = $payment->payment_account_id;

            $payment->update(['payment_account_id' => $bank->id]);
            $fresh->updateQuietly(['kas_kecil_id' => null, 'payment_account_id' => $bank->id, 'reference' => $reference]);
            self::syncBalances(collect([$box, $bank->id]));
        });
    }

    private static function expensePayment(Expense $expense, mixed $previous = null): ?Transaction
    {
        return Transaction::where('reference_type', Transaction::REFERENCE_EXPENSE)->where('reference_id', $expense->id)
            ->where('type', Transaction::TYPE_OUT)
            ->where(fn ($query) => $query->whereIn('payment_account_id', PaymentAccount::kasKecil()->select('id'))
                ->orWhereIn('payment_account_id', array_filter([$expense->kas_kecil_id, $previous])))
            ->first();
    }

    /**
     * Nota yang dibayar lewat transfer bank dihapus: mutasinya kembali ke
     * Pembayaran tanpa bukti, karena uangnya memang sudah keluar dari bank.
     */
    private static function releaseMutation(Transaction $transaction): void
    {
        RealisasiItem::withTrashed()->whereKey($transaction->reference_id)->update(['bank_account_id' => null]);

        BankMutation::with('paymentAccount')->where('payment_account_id', $transaction->payment_account_id)->where('direction', 'out')->get()
            ->filter(fn (BankMutation $mutation) => collect($mutation->targets)->contains(fn (array $target) => (int) ($target['transaction_id'] ?? 0) === $transaction->id))
            ->each(function (BankMutation $mutation) {
                $mutation->delete();
                UnprovenPayment::remember($mutation->paymentAccount, [[
                    'key'         => $mutation->fingerprint,
                    'date'        => $mutation->mutation_date->toDateString(),
                    'direction'   => $mutation->direction,
                    'amount'      => (float) $mutation->amount,
                    'description' => $mutation->description,
                    'balance'     => $mutation->balance === null ? null : (float) $mutation->balance,
                ]], [['status' => 'none', 'note' => 'Nota yang dibayar transfer ini dihapus. Unggah nota penggantinya, lalu cocokkan lagi.']]);
            });
    }

    /**
     * Finance memindahkan nota expense ke project: menjadi realisasi $advance
     * (memakai plafonnya, potongan Kas Kecil ikut pindah), expense-nya dihapus.
     *
     * @throws InvalidArgumentException
     */
    public static function moveToAdvance(Expense $expense, Advance $advance): Realisasi
    {
        return DB::transaction(function () use ($expense, $advance) {
            $expense = Expense::lockForUpdate()->findOrFail($expense->getKey());

            if (! self::movable($expense)) {
                throw new InvalidArgumentException('Expense ini sudah dibayar dari rekening bank, jadi tidak bisa dipindah.');
            }

            $disk  = Storage::disk('public');
            $files = [];

            if ($expense->attachment && $disk->exists($expense->attachment)) {
                // Disalin: menghapus batch menghapus filenya, sedangkan expense masih bisa dipulihkan.
                $path = "realisasi/{$advance->id}/" . Str::uuid() . '.' . pathinfo($expense->attachment, PATHINFO_EXTENSION);
                $disk->copy($expense->attachment, $path);
                $files[] = ['original_name' => basename($expense->attachment), 'filepath' => $path, 'filesize' => $disk->size($path), 'mime_type' => $disk->mimeType($path) ?: null];
            }

            $batch = app(RealisasiService::class)->createBatch($advance, [
                'uploaded_by'  => $expense->user_id,
                'notes'        => "Dipindah dari expense #{$expense->id}",
                'kas_kecil_id' => $expense->kas_kecil_id,
            ], [[
                'name'         => Str::limit((string) $expense->keterangan_expense, 100, ''),
                'description'  => $expense->keterangan_expense,
                'quantity'     => 1,
                'price'        => (float) $expense->amount,
                'receipt_date' => $expense->submission_date?->toDateString(),
                'receipt_time' => $expense->receipt_time,
            ]], $files);

            $expense->delete();

            return $batch;
        });
    }

    /** Belum dibayar, atau dipotong otomatis dan belum dikaitkan ke mutasi. */
    public static function movable(Expense $expense): bool
    {
        return in_array($expense->status, ['Pending', 'Disetujui'], true)
            || ($expense->status === 'Dibayarkan' && $expense->kas_kecil_id && (int) $expense->kas_kecil_id === (int) $expense->payment_account_id);
    }

    /** Advance yang bisa menerima nota dari Kas Kecil: plafonnya belum dibayar di depan. */
    public static function targets(): Builder
    {
        return AdvanceParallel::whereRealizable(Advance::query(), [Advance::STATUS_REALIZED_USER, Advance::STATUS_DIBAYARKAN])
            ->where(fn (Builder $query) => $query->where('pay_parallel', true)->orWhere('status', Advance::STATUS_DISETUJUI));
    }

    private static function syncBalances(Collection $accountIds): void
    {
        PaymentAccount::whereKey($accountIds->filter()->unique()->all())->get()->each->syncBalanceFromTransactions();
    }

    /** Nama pemegang (kata 3 huruf ke atas) tertulis di berita transfer. */
    private static function names(PaymentAccount $box, string $text): bool
    {
        $words = array_filter(preg_split('/[^\p{L}]+/u', mb_strtoupper((string) $box->account_holder)) ?: [], fn (string $word) => mb_strlen($word) >= 3);

        return $words !== [] && collect($words)->contains(fn (string $word) => preg_match('/\b' . preg_quote($word, '/') . '\b/u', $text));
    }
}
