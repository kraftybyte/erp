<?php

namespace App\Filament\Resources;

use App\Filament\Filters\SubmissionDateFilter;
use App\Enums\FinanceCategory;
use App\Filament\Resources\AdvanceResource\Pages;
use App\Filament\Resources\AdvanceResource\RelationManagers;
use App\Helpers\ClientLabel;
use App\Helpers\Money;
use App\Models\Advance;
use App\Models\PaymentAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdvanceParallel;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\Project;

class AdvanceResource extends Resource 
{
    protected static ?string $model = Advance::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    public static function getNavigationLabel(): string
    {
        return \App\Helpers\NavigationHelper::getLabel('advance', 'Advance');
    }

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return __("Finance");
    }

    public static function form(Form $form): Form
    {
        $categories = FinanceCategory::options();

        return $form
            ->schema([
                // Pengaju & status diisi server saat dibuat (Create…::mutateFormDataBeforeCreate),
                // bukan dari field tersembunyi yang bisa diubah di browser.
                Forms\Components\DatePicker::make('submission_date')
                    ->label('Tanggal Pengajuan')
                    ->default(now())
                    ->required(),

                Forms\Components\Select::make('project_id')
                    ->label('Pilih Project')
                    ->searchable()
                    ->getOptionLabelFromRecordUsing(function (Project $record): string {
                        $namaPic = $record->deal?->nama_pic ?? '-';
                        $perusahaan = $record->deal?->nama_perusahaan ?? '-';
                        return "{$namaPic} - {$perusahaan} | {$record->nama_project}";
                    })
                    ->getSearchResultsUsing(fn (string $search): array => Project::with('deal')
                        ->whereHas('deal', fn ($q) => $q->where('nama_perusahaan', 'like', '%' . $search . '%'))
                        ->orWhereHas('deal', fn ($q) => $q->where('nama_pic', 'like', '%' . $search . '%'))
                        ->orWhere('nama_project', 'like', '%' . $search . '%')
                        ->limit(20)
                        ->get()
                        ->mapWithKeys(function ($project) {
                            $namaPic = $project->deal?->nama_pic ?? '-';
                            $perusahaan = $project->deal?->nama_perusahaan ?? '-';
                            return [$project->id => "{$namaPic} - {$perusahaan} | {$project->nama_project}"];
                        })
                        ->toArray()
                    )
                    ->options(fn (): array => Project::with('deal')->latest()->limit(50)->get()
                        ->mapWithKeys(function ($project) {
                            $namaPic = $project->deal?->nama_pic ?? '-';
                            $perusahaan = $project->deal?->nama_perusahaan ?? '-';
                            return [$project->id => "{$namaPic} - {$perusahaan} | {$project->nama_project}"];
                        })
                        ->toArray()
                    )
                    ->required(),

                Forms\Components\TextInput::make('nama_project')
                    ->label('Nama project (opsional)')
                    ->maxLength(150)
                    ->helperText('Isi kalau project ini punya sebutan sendiri, mis. "Booth Pameran JCC".'),

                Forms\Components\Select::make('category')
                    ->label('Kategori')
                    ->options($categories)
                    ->searchable()
                    ->required(),

                Forms\Components\Textarea::make('keterangan_advance')
                    ->label('Keterangan Advance')
                    ->required(),

                Forms\Components\TextInput::make('amount')
                    ->label('Nominal')
                    ->numeric()
                    ->required()
                    ->prefix('Rp')
                    ->formatStateUsing(fn($state) => Money::inputValue($state)),
            ]);
    }

    /**
     * Approve/Reject advance yang masih Pending. Status dibaca ulang di dalam
     * kunci baris: dua orang yang menekan bersamaan, atau tampilan yang sudah
     * usang, tidak bisa mengubah advance yang sudah diproses.
     */
    protected static function decidePending(Advance $record, array $changes): void
    {
        $updated = DB::transaction(function () use ($record, $changes) {
            $advance = Advance::lockForUpdate()->find($record->getKey());

            if ($advance?->status !== Advance::STATUS_PENDING) {
                return false;
            }

            $advance->update($changes);

            return true;
        });

        if (! $updated) {
            \Filament\Notifications\Notification::make()
                ->title('Advance ini sudah diproses')
                ->body('Statusnya bukan Pending lagi. Muat ulang halaman untuk melihat status terbaru.')
                ->warning()
                ->send();
        }
    }

    public static function getEloquentQuery(): Builder
    {
        // User sales: hanya advance dari project di deal yang dipilih di User Management.
        $deals = auth()->user()?->limitedDealIds();

        return $deals === null
            ? parent::getEloquentQuery()
            : parent::getEloquentQuery()->whereIn('project_id', Project::whereIn('deal_id', $deals)->select('id'));
    }

    public static function table(Table $table): Table
    {
        return $table
        ->modifyQueryUsing(function (Builder $query) {
            /** @var User|null $currentUser */
            $currentUser = Auth::user();

            // Pengelola keuangan (izin restore_advance, sama dengan AdvancePolicy) melihat semua data;
            // user sales melihat advance deal-nya (dibatasi di getEloquentQuery()).
            if ($currentUser?->can('restore_advance') || $currentUser?->limitedDealIds() !== null) {
                return $query->with(['user', 'paidBy', 'project', 'project.deal', 'paymentAccount', 'realizasis.items']);
            }

            // Jika bukan, hanya tampilkan data miliknya sendiri
            return $query->with(['user', 'paidBy', 'project', 'project.deal', 'paymentAccount', 'realizasis.items'])->where('user_id', $currentUser?->id);
        })

            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable()
                    ->alignCenter()
                    ->size('sm'),

                Tables\Columns\TextColumn::make('user.fullName')
                    ->label('Pemohon')
                    ->description(fn (Advance $record): string => $record->submission_date?->format('d M Y') ?? '', position: 'below')
                    ->sortable(),

                Tables\Columns\TextColumn::make('category')
                    ->label('Kategori')
                    ->badge()
                    ->sortable()
                    ->color('gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                // Klien di baris pertama, nama project di bawahnya (dulu hanya
                // perusahaan dari deal, tanpa nama project).
                Tables\Columns\TextColumn::make('project.nama_project')
                    ->label('Project')
                    ->state(fn (Advance $record) => $record->project ? (ClientLabel::projectParts($record->project)[0] ?? '-') : '-')
                    ->description(fn (Advance $record) => implode(' · ', array_filter([$record->project ? ClientLabel::projectParts($record->project)[1] : null, $record->nama_project])) ?: null)
                    ->wrap()
                    ->extraAttributes(['style' => 'min-width: 12rem']),

                // Diajukan dan dicairkan dalam satu kolom supaya tabel muat di layar.
                Tables\Columns\TextColumn::make('amount')
                    ->label('Nominal')
                    ->sortable()
                    ->alignEnd()
                    ->formatStateUsing(fn ($state) => Money::rupiah($state))
                    ->description(fn (Advance $record) => match (true) {
                        (float) $record->paid <= 0                              => 'Belum dicairkan',
                        (float) $record->paid !== (float) $record->amount       => 'Dicairkan ' . Money::rupiah($record->paid),
                        default                                                 => null,
                    }),

                Tables\Columns\TextColumn::make('realisasi_display')
                    ->label('Realisasi')
                    ->alignEnd()
                    ->state(function (Advance $record): string {
                        if ((float) $record->paid <= 0) {
                            return '-';
                        }

                        return Money::rupiah($record->realizasis->flatMap->items->sum('subtotal'));
                    })
                    ->description(function (Advance $record): ?string {
                        // Bayar paralel: dibanding yang disetujui, karena pembayarannya menyusul.
                        $paid = $record->realisasiBasis();
                        if ($paid <= 0) {
                            return null;
                        }

                        $total     = (float) $record->realizasis->flatMap->items->sum('subtotal');
                        $remaining = $paid - $total;
                        $pct       = round($total / $paid * 100);

                        return "{$pct}% · " . match (true) {
                            $remaining > 0 => 'sisa ' . Money::rupiah($remaining),
                            $remaining < 0 => 'lebih ' . Money::rupiah($remaining),
                            default        => 'pas',
                        };
                    })
                    ->tooltip(fn (Advance $record) => $record->realizasis->count() . ' batch realisasi'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->sortable()
                    ->badge()
                    ->formatStateUsing(fn (Advance $record) => $record->getStatusLabel())
                    ->color(fn (Advance $record) => $record->getStatusBadgeClass())
                    ->description(fn (Advance $record) => match (true) {
                        $record->status === Advance::STATUS_DITOLAK => Str::limit((string) $record->rejection_reason, 60) ?: null,
                        $record->paysParallel() && $record->status !== Advance::STATUS_SELESAI => 'bayar paralel · dibayar ' . Money::rupiah($record->paid),
                        $record->status === Advance::STATUS_DIBAYARKAN => $record->paidBy ? 'oleh ' . $record->paidBy->fullName : null,
                        default => null,
                    })
                    ->wrap(),
            ])
            ->filters([
                SubmissionDateFilter::make(),
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'Pending' => 'Pending',
                        'Disetujui' => 'Disetujui',
                        'Ditolak' => 'Ditolak',
                        'Dibayarkan' => 'Dibayarkan',
                        'Sedang di-Realisasi' => 'Sedang di-Realisasi',
                        'Sedang di-Realisasi User' => 'Sedang di-Realisasi User',
                        'Siap Diselesaikan' => 'Siap Diselesaikan',
                        'Selesai' => 'Selesai',
                    ]),
                // Export Excel mengikuti filter ini: satu project saja.
                Tables\Filters\SelectFilter::make('project_id')
                    ->label('Project')
                    ->searchable()
                    ->options(fn () => Project::with('deal')->whereIn('id', Advance::select('project_id'))->latest()->get()
                        ->mapWithKeys(fn (Project $project) => [$project->id => ClientLabel::project($project)])
                        ->all()),
                Tables\Filters\SelectFilter::make('payment_account_id')
                    ->label('Rekening')
                    ->options(fn () => PaymentAccount::active()->get()->mapWithKeys(fn ($account) => [$account->id => $account->name])),
            ])
            ->actions([
                Tables\Actions\Action::make('realisasi')
                ->link()
                ->size('xs')
                ->icon('heroicon-o-document-check')
                ->color('gray')
                ->label('Realisasi')
                ->url(fn ($record) => '/admin/advances/' . $record->id . '/realisasi')
                ->visible(fn ($record) => $record->status === Advance::STATUS_SELESAI || AdvanceParallel::isOpen($record)),

                Tables\Actions\Action::make('convert_to_pay')
                    ->button()
                    ->size('xs')
                    ->color('warning')
                    ->label(fn (Advance $record) => $record->status === Advance::STATUS_DISETUJUI ? 'Bayarkan Pengajuan' : 'Bayar Realisasi')
                    ->action(function ($record, array $data) {
                        // Status dibaca ulang di bawah kunci baris: hidden() hanya berlaku
                        // saat halaman di-render, jadi dua orang bisa menekan bersamaan.
                        try {
                            app(\App\Services\Payout::class)->advance(
                                $record,
                                (float) $data['paid'],
                                PaymentAccount::findOrFail($data['payment_account_id']),
                                Auth::user(),
                                [
                                    'reference_number' => $data['reference_number'] ?? null,
                                    'attachment_pay'   => $data['attachment_pay'] instanceof \Illuminate\Http\UploadedFile
                                        ? $data['attachment_pay']->storeAs('payments', uniqid() . '-' . now()->format('d-m-Y') . '.' . $data['attachment_pay']->getClientOriginalExtension())
                                        : $data['attachment_pay'],
                                ],
                                isset($data['paid_at']) ? \Illuminate\Support\Carbon::parse($data['paid_at']) : null,
                            );
                        } catch (\App\Exceptions\PayoutException $e) {
                            throw ValidationException::withMessages(['payment_account_id' => $e->getMessage()]);
                        }
                    })
                    ->form([
                        // Tanggal di bukti bayar, bukan hari tombol ini ditekan.
                        Forms\Components\DatePicker::make('paid_at')
                            ->label('Tanggal Bayar')
                            ->default(now())
                            ->maxDate(now())
                            ->required(),
                        Forms\Components\TextInput::make('paid')
                            ->label('Nominal yang Dibayarkan')
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            // Batas atas mengikuti nominal yang diajukan. Pesan errornya sudah
                            // ada sejak awal, tapi aturannya tidak pernah terpasang.
                            // Bayar paralel: bertahap, sampai sisa yang boleh dibayar.
                            ->maxValue(fn(Advance $record) => static::maxPayment($record))
                            ->prefix('Rp')
                            ->default(fn(Advance $record) => static::paysInStages($record) ? AdvanceParallel::suggested($record) : $record->amount)
                            ->helperText(fn(Advance $record) => static::paysInStages($record)
                                ? 'Sudah dibayar Rp ' . number_format((float) $record->paid, 0, ',', '.') . ' · realisasi Rp ' . number_format($record->realizedTotal(), 0, ',', '.')
                                    . ' · maksimal Rp ' . number_format(static::maxPayment($record), 0, ',', '.') . '.'
                                : 'Maksimal Rp ' . number_format((float) $record->amount, 0, ',', '.') . ' sesuai pengajuan.')
                            ->formatStateUsing(fn($state) => Money::inputValue($state))
                            ->validationMessages([
                                'lte' => 'Nominal yang dibayarkan tidak boleh lebih dari jumlah pengeluaran yang diajukan.',
                                'max' => 'Nominal yang dibayarkan tidak boleh lebih dari jumlah pengeluaran yang diajukan.',
                                'min' => 'Nominal yang dibayarkan harus lebih dari nol.',
                            ]),
                        Forms\Components\TextInput::make('reference_number')
                            ->label('Nomor Referensi')
                            ->placeholder('Opsional'),
                        Forms\Components\FileUpload::make('attachment_pay')
                            ->label('Bukti Pembayaran')
                            ->acceptedFileTypes(['image/*', 'application/pdf'])
                            ->directory('advance/payments/' . now()->format('Y/m/d'))
                            ->placeholder('Opsional - Upload bukti pembayaran'),
                        Forms\Components\Select::make('payment_account_id')
                            ->label('Pilih Rekening')
                            ->searchable()
                            ->options(fn () => PaymentAccount::active()->get()->mapWithKeys(fn ($account) =>
                                [$account->id => "{$account->name} ({$account->bank_name}) - {$account->getFormattedBalance()}"]
                            ))
                            ->required(),
                    ])
                        ->requiresConfirmation()
                        ->color('success')
                        ->icon('heroicon-o-credit-card')
                        // Advance yang disetujui dan belum dibayar, atau bayar paralel yang
                        // masih punya sisa yang boleh dibayar. Dulu tombolnya juga muncul pada
                        // advance yang sudah dibayar penuh; aksinya menolak, tapi menyesatkan.
                        ->hidden(fn(Advance $record) =>
                        !Auth::user()?->can('restore_advance') ||
                        ! ($record->status === Advance::STATUS_DISETUJUI || (static::paysInStages($record) && AdvanceParallel::payable($record) > 0))
                    ),

                /*
                | Approve & Reject hanya untuk advance yang masih Pending. Dulu tombolnya
                | juga muncul pada advance yang sudah dicairkan (mis. "Sedang di-Realisasi
                | User"): Approve mengembalikannya ke Disetujui sehingga bisa dibayar kedua
                | kali, Reject membatalkan advance yang uangnya sudah keluar.
                */
                Tables\Actions\Action::make('approve')
                    ->label('Approve')
                    ->action(fn (Advance $record) => static::decidePending($record, ['status' => Advance::STATUS_DISETUJUI]))
                    ->requiresConfirmation()
                    ->color('success')
                    ->icon('heroicon-o-check-circle')
                    ->hidden(fn($record) =>
                    !Auth::user()?->can('restore_advance') ||
                    $record->status !== Advance::STATUS_PENDING
                ),

                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->action(fn (Advance $record, array $data) => static::decidePending($record, [
                        'status'           => Advance::STATUS_DITOLAK,
                        'rejection_reason' => $data['rejection_reason'],
                    ]))
                    ->form([
                        Forms\Components\Textarea::make('rejection_reason')
                            ->label('Alasan Penolakan')
                            ->required(),
                    ])
                    ->requiresConfirmation()
                    ->color('danger')
                    ->icon('heroicon-o-x-circle')
                    ->hidden(fn($record) =>
                    !Auth::user()?->can('restore_advance') ||
                    $record->status !== Advance::STATUS_PENDING
                ),

                // Aksi lain di menu ⋮ supaya kolom aksi tidak mendorong tabel keluar layar;
                // persetujuan kelebihan dan penyelesaian juga ada di halaman Realisasi.
                Tables\Actions\ActionGroup::make([
                    // Action untuk menyetujui overrun
                    Tables\Actions\Action::make('approveOverrun')
                        ->label('Setujui Overrun')
                        ->action(function ($record) {
                            $service = new \App\Services\RealisasiService();
                            $service->approveOverrun($record);
                        })
                        ->requiresConfirmation()
                        ->color('warning')
                        ->icon('heroicon-o-check-circle')
                        ->hidden(fn($record) =>
                        !Auth::user()?->can('restore_advance') ||
                        $record->overrun_approved_by !== null ||
                        !in_array($record->status, ['Sedang di-Realisasi User'])
                    ),


                    Tables\Actions\Action::make('selesai')
                        ->label('Selesaikan Advance')
                        ->action(function ($record) {
                            $service = new \App\Services\RealisasiService();

                            // Ditolak dengan pesan; dulu exception membuat halaman error.
                            $totalRealisasi = $service->getTotalRealisasi($record);
                            $remaining = (float) $record->paid - $totalRealisasi;
                            $refusal = match (true) {
                                $remaining < 0 && !$record->overrun_approved_by => 'Kelebihan realisasi belum disetujui Finance.',
                                !$service->isReadyToClose($record)             => 'Realisasi belum sama dengan nominal yang dicairkan. Catat pengembalian sisa atau setujui kelebihannya dulu.',
                                default                                         => null,
                            };

                            if ($refusal) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Advance belum bisa diselesaikan')
                                    ->body($refusal)
                                    ->warning()
                                    ->send();

                                return;
                            }

                            // Finish the advance
                            $service->finishAdvance($record);
                        })
                        ->requiresConfirmation()
                        ->color('success')
                        ->icon('heroicon-o-check-circle')
                        ->hidden(fn($record) =>
                        !Auth::user()?->can('restore_advance') ||
                        !in_array($record->status, ['Sedang di-Realisasi User'])
                    ),

                    \App\Filament\Actions\ChangePaymentDateAction::table()
                        ->authorize(fn () => auth()->user()->can('restore_advance', Advance::class))
                        ->visible(fn (Advance $record) => (float) $record->paid > 0),

                    Tables\Actions\ViewAction::make()->label('Detail'),
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\DeleteAction::make()->label('Hapus'),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAdvances::route('/'),
            'create' => Pages\CreateAdvance::route('/create'),
            'view' => Pages\ViewAdvance::route('/{record}'),
            'edit' => Pages\EditAdvance::route('/{record}/edit'),
            'realisasi' => Pages\RealisasiAdvance::route('/{record}/realisasi'),
        ];
    }

    /**
     * Advance bayar paralel yang sedang direalisasi: dibayar bertahap.
     */
    private static function paysInStages(Advance $record): bool
    {
        return $record->status !== Advance::STATUS_DISETUJUI && AdvanceParallel::allows($record)
            && in_array($record->status, AdvanceParallel::REALIZING, true);
    }

    private static function maxPayment(Advance $record): float
    {
        return static::paysInStages($record) || $record->paysParallel()
            ? AdvanceParallel::payable($record)
            : (float) $record->amount;
    }
}
