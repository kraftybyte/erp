<?php

namespace App\Filament\Resources\BankMutationResource\Pages;

use App\Filament\Resources\BankMutationResource;
use App\Models\PaymentAccount;
use App\Models\UnprovenPayment;
use App\Services\BankStatement\AiReconciler;
use App\Services\BankStatement\MutationMatcher;
use App\Services\BankStatement\MutationRecorder;
use App\Services\BankStatement\StatementReader;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

/**
 * Unggah mutasi rekening langsung dari ERP, dengan mesin yang sama dengan
 * /mutasi di bot keuangan: file dibaca, tiap baris dicarikan pasangannya,
 * Finance memilih, lalu Catat. Tidak ada yang berubah sebelum Catat.
 *
 * Hasil baca dan pasangan dikunci (#[Locked]) supaya tidak bisa diubah dari
 * browser; yang bisa diubah hanya pilihan per baris, dan pilihan itu
 * diperiksa lagi terhadap pasangan yang dikunci saat Catat.
 */
class UploadMutations extends Page
{
    protected static string $resource = BankMutationResource::class;

    protected static string $view = 'filament.bank-mutations.upload';

    protected static ?string $title = 'Unggah mutasi';

    // Izin Shield yang sama dengan /mutasi di bot (Roles → Bank Mutation → Create).
    private const PERMISSION = 'create_bank::mutation';

    // Baris yang bisa dicatat: pasangan pasti, yang perlu dipilih, yang sudah tercatat (dikaitkan), biaya/bunga bank.
    private const PICKABLE = ['sure', 'review', 'recorded', 'fee'];

    public ?array $data = [];

    #[Locked]
    public array $statement = [];

    #[Locked]
    public array $rows = [];

    #[Locked]
    public array $results = [];

    #[Locked]
    public ?int $accountId = null;

    #[Locked]
    public ?string $upload = null;

    #[Locked]
    public ?array $ai = null;

    #[Locked]
    public ?array $outcome = null;

    /** @var array<int, string> indeks baris => indeks kandidat, '' = tidak dicatat */
    public array $picks = [];

    public static function canAccess(array $parameters = []): bool
    {
        return parent::canAccess($parameters) && (bool) auth()->user()?->can(self::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->form->fill();
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\FileUpload::make('files')
                    ->label('File mutasi')
                    ->helperText('E-statement BCA (PDF) atau CSV/Excel dari internet banking: dibaca langsung. PDF bank lain dan screenshot (boleh beberapa sekaligus) dibaca AI.')
                    ->multiple()
                    ->storeFiles(false)
                    ->maxSize(12 * 1024)
                    ->required(),
                Forms\Components\Select::make('payment_account_id')
                    ->label('Rekening')
                    ->options(fn () => PaymentAccount::active()->notKasKecil()->orderBy('name')->get()
                        ->mapWithKeys(fn (PaymentAccount $account) => [$account->id => "{$account->name} · {$account->bank_name} {$account->account_number}"]))
                    ->placeholder('Sesuai nomor rekening di mutasi'),
            ])
            ->statePath('data');
    }

    public function read(): void
    {
        abort_unless(static::canAccess(), 403);
        // PDF bank lain dan screenshot dibaca AI; bisa lebih dari 30 detik.
        @set_time_limit(180);

        $state  = $this->form->getState();
        $files  = array_values($state['files'] ?? []);
        $reader = app(StatementReader::class);
        $result = count($files) > 1
            ? $reader->readImages(array_map(fn ($file) => $file->get(), $files))
            : $reader->read($files[0]->get(), $files[0]->getClientOriginalName());

        if (isset($result['error'])) {
            Notification::make()->title('Mutasi belum bisa dibaca')->body($result['error'])->danger()->send();

            return;
        }

        $statement = $result['statement'];
        $account   = PaymentAccount::active()->find($state['payment_account_id'] ?? null)
            ?? PaymentAccount::forStatement($statement['account_number'] ?? null);

        if (! $account) {
            Notification::make()
                ->title('Pilih rekeningnya')
                ->body(($statement['account_number'] ?? null)
                    ? "Nomor rekening di mutasi ({$statement['account_number']}) tidak ada di daftar rekening ERP."
                    : 'Nomor rekening tidak tertera di mutasi.')
                ->warning()
                ->send();

            return;
        }

        $this->statement = array_diff_key($statement, ['rows' => true]);
        $this->rows      = $statement['rows'];
        $this->accountId = $account->id;
        $this->upload    = (string) Str::uuid();
        $this->outcome   = null;
        $this->analyze(withAi: true);
    }

    public function record(): void
    {
        abort_unless(static::canAccess(), 403);

        $account = PaymentAccount::find($this->accountId);
        $items   = [];

        foreach ($this->picks as $index => $pick) {
            $result = $this->results[$index] ?? null;

            if (! is_numeric($pick) || ! $result || ! in_array($result['status'], self::PICKABLE, true) || ! isset($result['candidates'][(int) $pick])) {
                continue;
            }

            $items[] = ['row' => $this->rows[$index], 'targets' => $result['candidates'][(int) $pick]['targets']];
        }

        if (! $account || $items === []) {
            Notification::make()->title('Belum ada mutasi yang dipilih untuk dicatat.')->warning()->send();

            return;
        }

        $outcome = app(MutationRecorder::class)->record($account, auth()->user(), $items, $this->upload);
        $targets = collect($outcome['recorded'])->flatMap(fn (array $item) => $item['targets']);
        $count   = fn (callable $filter) => $targets->filter($filter)->count();

        $this->outcome = [
            'recorded' => count($outcome['recorded']),
            'lines'    => array_values(array_filter([
                ($n = $count(fn ($t) => $t['type'] === 'invoice' && empty($t['linked']))) ? "{$n} invoice dibayar" : null,
                ($n = $count(fn ($t) => $t['type'] === 'expense' && empty($t['linked']))) ? "{$n} expense dibayarkan" : null,
                ($n = $count(fn ($t) => $t['type'] === 'advance' && empty($t['linked']))) ? "{$n} advance dibayarkan" : null,
                ($n = $count(fn ($t) => in_array($t['type'], ['bank_fee', 'bank_interest'], true))) ? "{$n} biaya/bunga bank dicatat" : null,
                ($n = $count(fn ($t) => $t['type'] === 'new_expense')) ? "{$n} expense gaji/lembur/fee dicatat" : null,
                ($n = $count(fn ($t) => $t['type'] === 'petty_cash')) ? "{$n} petty cash dicatat" : null,
                ($n = $count(fn ($t) => $t['type'] === 'nota')) ? "{$n} transfer dikaitkan ke nota advance" : null,
                ($n = $count(fn ($t) => ! empty($t['linked']))) ? "{$n} pembayaran yang sudah tercatat: tanggal bayarnya disamakan dengan mutasi" : null,
            ])),
            'failed'  => array_map(fn (array $failed) => ['row' => self::rowLabel($failed['row']), 'reason' => $failed['reason']], $outcome['failed']),
            'balance' => (float) $account->fresh()->current_balance,
        ];

        Notification::make()->title(count($outcome['recorded']) . ' mutasi dicatat')->success()->send();

        // Dicocokkan ulang: yang baru dicatat jadi "sudah dicatat", sisanya masih bisa dipilih.
        $this->analyze(withAi: false);
    }

    public function restart(): void
    {
        $this->reset(['statement', 'rows', 'results', 'accountId', 'upload', 'ai', 'outcome', 'picks']);
        $this->form->fill();
    }

    public function getAccount(): ?PaymentAccount
    {
        return $this->accountId ? PaymentAccount::find($this->accountId) : null;
    }

    public function selectedCount(): int
    {
        return count(array_filter($this->picks, fn ($pick) => is_numeric($pick)));
    }

    public static function rowLabel(array $row): string
    {
        return Carbon::parse($row['date'])->locale('id')->translatedFormat('j M Y') . ' · ' . Str::limit($row['description'], 60)
            . ' · ' . ($row['direction'] === 'in' ? '+' : '-') . 'Rp ' . number_format((float) $row['amount'], 0, ',', '.');
    }

    private function analyze(bool $withAi): void
    {
        $account = PaymentAccount::findOrFail($this->accountId);
        $results = app(MutationMatcher::class)->match($this->rows, $account);
        UnprovenPayment::remember($account, $this->rows, $results);

        if ($withAi) {
            // Pendapat kedua dari AI, sama dengan bot; dilewati bila Gemini belum diatur.
            $review   = app(AiReconciler::class)->review($this->rows, $results);
            $results  = $review['results'];
            $this->ai = ['summary' => $review['summary'], 'error' => $review['error']];
        }

        $this->results = $results;
        // Yang pasti dan yang sudah tercatat langsung terpilih; yang lain dipilih sendiri.
        $this->picks   = array_map(
            fn (array $result) => in_array($result['status'], ['sure', 'recorded'], true) && $result['candidates'] ? (string) ($result['pick'] ?? 0) : '',
            $results,
        );
    }
}
