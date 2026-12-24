<?php

namespace App\Filament\Resources;

use App\Enums\FinanceCategory;
use App\Exceptions\PayoutException;
use App\Filament\Resources\UnprovenPaymentResource\Pages;
use App\Helpers\Money;
use App\Models\UnprovenPayment;
use App\Services\BankStatement\MutationMatcher;
use App\Services\BankStatement\MutationRecorder;
use App\Services\BankStatement\UnprovenReceipt;
use BezhanSalleh\FilamentShield\Contracts\HasShieldPermissions;
use Filament\Actions\StaticAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Uang keluar di mutasi rekening yang belum ada pasangannya di ERP (nota
 * advance, expense, advance, gaji, petty cash). Barisnya tersimpan saat mutasi
 * diunggah (halaman Unggah mutasi atau /mutasi di bot) dan hilang saat
 * mutasinya dicatat. Unggah struk = notanya belum ada di ERP, dimasukkan dari
 * sini ke expense atau advance; Cocokkan = cari pasangan lagi (mis. setelah notanya
 * diunggah di advance) lalu catat; Tandai beres = memang tanpa bukti, dengan catatan.
 */
class UnprovenPaymentResource extends Resource implements HasShieldPermissions
{
    protected static ?string $model = UnprovenPayment::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-magnifying-glass';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Pembayaran tanpa bukti';

    protected static ?string $modelLabel = 'pembayaran tanpa bukti';

    protected static ?string $pluralModelLabel = 'pembayaran tanpa bukti';

    protected static ?int $navigationSort = 4;

    /** @var array<int, array> hasil pencocokan per baris dalam satu request */
    private static array $matched = [];

    public static function getPermissionPrefixes(): array
    {
        return ['view_any', 'update'];
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) UnprovenPayment::unresolved()->count() ?: null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['paymentAccount', 'resolvedBy']))
            ->defaultSort('mutation_date', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('mutation_date')->label('Tanggal')->date('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('paymentAccount.name')->label('Rekening')->toggleable(),
                Tables\Columns\TextColumn::make('description')->label('Keterangan bank')->wrap()->limit(90)->searchable(),
                Tables\Columns\TextColumn::make('amount')
                    ->label('Nominal')
                    ->formatStateUsing(fn ($state) => Money::rupiah($state))
                    ->alignEnd()
                    ->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Total')->formatStateUsing(fn ($state) => Money::rupiah($state))),
                Tables\Columns\TextColumn::make('note')->label('Petunjuk')->wrap()->placeholder('—'),
                Tables\Columns\TextColumn::make('resolved_note')
                    ->label('Catatan beres')
                    ->description(fn (UnprovenPayment $record) => $record->resolved_at ? trim(($record->resolvedBy?->firstname ?? '') . ' · ' . $record->resolved_at->format('d M Y'), ' ·') : null)
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('resolved_at')
                    ->label('Status')
                    ->nullable()
                    ->placeholder('Semua')
                    ->trueLabel('Sudah beres')
                    ->falseLabel('Belum beres')
                    ->default(false),
                Tables\Filters\SelectFilter::make('bulan')
                    ->label('Bulan')
                    ->options(fn () => UnprovenPayment::query()->orderByDesc('mutation_date')->pluck('mutation_date')
                        ->mapWithKeys(fn ($date) => [Carbon::parse($date)->format('Y-m') => Carbon::parse($date)->locale('id')->translatedFormat('F Y')])
                        ->all())
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereBetween('mutation_date', [Carbon::parse($data['value'] . '-01')->toDateString(), Carbon::parse($data['value'] . '-01')->endOfMonth()->toDateString()])
                        : $query),
                Tables\Filters\SelectFilter::make('payment_account_id')->label('Rekening')->relationship('paymentAccount', 'name'),
            ])
            ->actions([
                Tables\Actions\Action::make('receipt')
                    ->label('Unggah struk')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->authorize('update')
                    ->visible(fn (UnprovenPayment $record) => ! $record->resolved_at)
                    ->modalHeading(fn (UnprovenPayment $record) => 'Struk untuk ' . Money::rupiah($record->amount))
                    ->modalDescription(fn (UnprovenPayment $record) => $record->mutation_date->locale('id')->translatedFormat('j F Y') . ' · ' . $record->description)
                    ->modalSubmitActionLabel('Simpan dan catat')
                    ->form(fn (UnprovenPayment $record) => self::receiptForm($record))
                    ->action(fn (UnprovenPayment $record, array $data, Tables\Actions\Action $action) => self::recordReceipt($record, $data, $action)),
                Tables\Actions\Action::make('match')
                    ->label('Cocokkan')
                    ->icon('heroicon-o-magnifying-glass')
                    ->authorize('update')
                    ->visible(fn (UnprovenPayment $record) => ! $record->resolved_at)
                    ->modalHeading('Pasangan pembayaran ini')
                    ->modalSubmitActionLabel('Catat')
                    ->modalSubmitAction(fn (StaticAction $action, UnprovenPayment $record) => self::match($record)['candidates'] ? $action : false)
                    ->form(fn (UnprovenPayment $record) => self::matchForm($record))
                    ->action(fn (UnprovenPayment $record, array $data) => self::recordMatch($record, $data)),
                Tables\Actions\Action::make('resolve')
                    ->label('Tandai beres')
                    ->icon('heroicon-o-check')
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (UnprovenPayment $record) => ! $record->resolved_at)
                    ->modalDescription('Untuk uang keluar yang memang tidak punya nota, mis. pindah ke rekening sendiri. Barisnya tetap bisa dilihat di filter Sudah beres.')
                    ->form([
                        Forms\Components\TextInput::make('resolved_note')->label('Catatan')->required()->maxLength(500),
                    ])
                    ->action(fn (UnprovenPayment $record, array $data) => $record->update([
                        'resolved_at'   => now(),
                        'resolved_by'   => auth()->id(),
                        'resolved_note' => $data['resolved_note'],
                    ])),
                Tables\Actions\Action::make('reopen')
                    ->label('Buka lagi')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (UnprovenPayment $record) => (bool) $record->resolved_at)
                    ->requiresConfirmation()
                    ->action(fn (UnprovenPayment $record) => $record->update(['resolved_at' => null, 'resolved_by' => null, 'resolved_note' => null])),
            ])
            ->bulkActions([]);
    }

    /** Hasil MutationMatcher untuk satu baris; status, pick, candidates, note. */
    public static function match(UnprovenPayment $record): array
    {
        return self::$matched[$record->id] ??= app(MutationMatcher::class)->match([$record->row()], $record->paymentAccount)[0];
    }

    private static function receiptForm(UnprovenPayment $record): array
    {
        $similar = self::match($record)['candidates'][0]['label'] ?? null;

        return [
            Forms\Components\Placeholder::make('similar')
                ->label('Mungkin sudah ada di ERP')
                ->content("{$similar}. Bila memang ini, tutup lalu pakai Cocokkan supaya tidak tercatat dua kali.")
                ->visible($similar !== null),
            Forms\Components\FileUpload::make('file')
                ->label('Foto atau PDF struk')
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                ->maxSize(5120)
                ->storeFiles(false)
                ->required(),
            Forms\Components\Radio::make('as')
                ->label('Masukkan ke')
                ->options(['expense' => 'Expense (keperluan kantor)', 'advance' => 'Advance (nota project)'])
                ->live()
                ->required(),
            Forms\Components\Select::make('advance_id')
                ->label('Advance')
                ->options(fn () => UnprovenReceipt::advances())
                ->searchable()
                ->visible(fn (Forms\Get $get) => $get('as') === 'advance')
                ->helperText('Hanya advance yang masih bisa menerima nota.')
                ->required(),
            Forms\Components\Select::make('category')
                ->label('Kategori')
                ->options(FinanceCategory::options())
                ->visible(fn (Forms\Get $get) => $get('as') === 'expense')
                ->required(),
            Forms\Components\TextInput::make('name')
                ->label('Untuk pembelian apa')
                ->maxLength(250)
                ->required(),
            Forms\Components\DatePicker::make('receipt_date')
                ->label('Tanggal struk')
                ->default($record->mutation_date->toDateString())
                ->maxDate(today())
                ->helperText('Laporan menghitung nota menurut tanggal ini.')
                ->required(),
        ];
    }

    private static function recordReceipt(UnprovenPayment $record, array $data, Tables\Actions\Action $action): void
    {
        try {
            $label = app(UnprovenReceipt::class)->record($record, auth()->user(), $data);
        } catch (PayoutException|InvalidArgumentException $e) {
            Notification::make()->title('Struk belum tersimpan')->body($e->getMessage())->danger()->send();
            $action->halt();
        }

        Notification::make()->title("Struk tersimpan di {$label}")->success()->send();
    }

    private static function matchForm(UnprovenPayment $record): array
    {
        $result = self::match($record);

        if (! $result['candidates']) {
            return [
                Forms\Components\Placeholder::make('hint')
                    ->label('Belum ada pasangan')
                    ->content($result['note'] ?? 'Unggah notanya lewat Unggah struk.'),
            ];
        }

        return [
            Forms\Components\Radio::make('pick')
                ->label('Catat sebagai')
                ->options(collect($result['candidates'])->map(fn (array $candidate) => $candidate['label'] . ($candidate['note'] ? " ({$candidate['note']})" : ''))->all())
                ->default($result['pick'] ?? null)
                ->helperText($result['note'])
                ->required(),
        ];
    }

    private static function recordMatch(UnprovenPayment $record, array $data): void
    {
        $candidate = is_numeric($data['pick'] ?? null) ? (self::match($record)['candidates'][(int) $data['pick']] ?? null) : null;

        if (! $candidate) {
            Notification::make()->title('Pasangannya berubah, coba Cocokkan lagi.')->warning()->send();

            return;
        }

        $outcome = app(MutationRecorder::class)->record($record->paymentAccount, auth()->user(), [['row' => $record->row(), 'targets' => $candidate['targets']]], (string) Str::uuid());

        if ($outcome['failed']) {
            Notification::make()->title('Belum tercatat')->body($outcome['failed'][0]['reason'])->danger()->send();

            return;
        }

        Notification::make()->title('Dicatat: ' . $candidate['label'])->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUnprovenPayments::route('/'),
        ];
    }
}
