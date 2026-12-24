<?php

namespace App\Filament\Resources;

use App\Filament\Filters\SubmissionDateFilter;
use App\Enums\FinanceCategory;
use App\Filament\Resources\ExpenseResource\Pages;
use App\Filament\Resources\ExpenseResource\RelationManagers;
use App\Helpers\ColorHelper;
use App\Helpers\Money;
use App\Models\Advance;
use App\Models\Expense;
use App\Services\KasKecil;
use App\Models\PaymentAccount;
use App\Models\Transaction;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use App\Models\User;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Storage;
use App\Models\Project;

class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrows-pointing-out';

    public static function getNavigationLabel(): string
    {
        return \App\Helpers\NavigationHelper::getLabel('expense', 'Expense');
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
                // Laporan pengeluaran menghitung dari tanggal ini; bot mengisinya dari tanggal di struk.
                Forms\Components\DatePicker::make('submission_date')
                    ->label('Tanggal bon/struk')
                    ->default(now())
                    ->required(),

                Forms\Components\Select::make('project_id')
                    ->label('Pilih Project')
                    ->options(fn () => cache()->remember('projects_list', 300, fn () => Project::all()->pluck('nama_perusahaan', 'id')))
                    ->searchable()
                    ->required(),

                Forms\Components\Select::make('category')
                    ->label('Kategori')
                    ->options($categories)
                    ->searchable()
                    ->required(),

                Forms\Components\Textarea::make('keterangan_expense')
                    ->label('Keterangan Expense')
                    ->required(),

                Forms\Components\TextInput::make('amount')
                    ->label('Nominal')
                    ->numeric()
                    ->required()
                    ->prefix('Rp')
                    ->formatStateUsing(fn($state) => Money::inputValue($state)),

                static::kasKecilField()
                    ->default(fn () => KasKecil::defaultFor(auth()->user())?->id)
                    // Expense yang dibayar dari rekening bank tidak bisa pindah ke Kas Kecil di sini.
                    ->visible(fn (?Expense $record) => auth()->user()->can('restore_expense')
                        && (($record?->kas_kecil_id !== null) || (KasKecil::enabled() && in_array($record?->status, [null, 'Pending', 'Disetujui'], true)))),
            ]);
    }

    /** Pilihan "Dibayar dari": Kas Kecil, atau kosong untuk transfer langsung dari rekening bank. */
    private static function kasKecilField(): Forms\Components\Select
    {
        return Forms\Components\Select::make('kas_kecil_id')
            ->label('Dibayar dari')
            ->options(fn () => KasKecil::options())
            // Kas Kecil yang sudah dinonaktifkan tetap terbaca di expense lamanya.
            ->getOptionLabelUsing(fn ($value) => KasKecil::find($value)?->name)
            ->placeholder('Transfer langsung dari rekening bank')
            ->helperText('Kas Kecil dipotong begitu expense disetujui dan notanya ada, pada tanggal struknya.');
    }

    public static function table(Table $table): Table
    {
        return $table
        ->modifyQueryUsing(function (Builder $query) {
            $user = auth()->user();

            // Pengelola keuangan (izin restore_expense, sama dengan ExpensePolicy) melihat semua data
            if ($user->can('restore_expense')) {
                return $query->with(['user', 'paidBy', 'project', 'paymentAccount']);
            }

            // Jika bukan, hanya tampilkan data miliknya sendiri
            return $query->with(['user', 'paidBy', 'project', 'paymentAccount'])->where('user_id', $user->id);
        })
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID Expense')
                    ->sortable()
                    ->wrap()
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('user.firstname')
                    ->label('Permohonan User')
                    ->formatStateUsing(fn($state, $record) => $record->user?->fullName ?? '-')
                    // Dulu tampil mentah "2026-08-24 00:00:00".
                    ->description(fn(Expense $record): string => $record->submission_date?->format('d M Y') ?? '', position: 'below')
                    ->sortable()
                    ->wrap(),

                // Kategori di bawah keterangan; kolom sendiri bisa dimunculkan lagi.
                Tables\Columns\TextColumn::make('keterangan_expense')
                    ->label('Keterangan')
                    ->description(fn (Expense $record) => $record->category)
                    ->sortable()
                    ->wrap()
                    ->lineClamp(2),

                Tables\Columns\TextColumn::make('category')
                    ->label('Kategori')
                    ->badge()
                    ->color('gray')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Nominal')
                    ->sortable()
                    ->formatStateUsing(fn($state) => 'Rp ' . number_format($state, 2, ',', '.')),

                Tables\Columns\TextColumn::make('paymentAccount.name')
                    ->label('Rekening')
                    ->formatStateUsing(fn($state, $record) => $state ?? '-')
                    ->badge()
                    ->color('gray')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->sortable()
                    ->badge()
                    ->color(fn ($record) => ColorHelper::status($record->status))
                    ->description(fn($record) => match ($record->status) {
                        'Ditolak' => trans($record->rejection_reason ?? ''),
                        'Dibayarkan' => $record->paidBy
                            ? 'oleh ' . $record->paidBy->fullName . ' pada ' . \Carbon\Carbon::parse($record->updated_at)->format('d M Y H:i')
                            : 'oleh unknown',
                        default => null,
                    })
                    ->wrap()
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('attachment')
                    ->label('Nota')
                    ->badge()
                    ->state(fn (Expense $record) => $record->attachment ? 'Lihat' : 'Belum ada')
                    ->color(fn (string $state) => $state === 'Lihat' ? 'info' : 'gray')
                    ->action(function ($record) {
                        if ($record && $record->attachment) {
                            return redirect()->to(asset('storage/' . $record->attachment));
                        } else {
                            return back()->with('error', 'Attachment not found.');
                        }
                    })
                    ->sortable()
                    ->alignCenter()
                    ->url(fn($record) => $record->attachment ? asset('storage/' . $record->attachment) : null)
                    ->openUrlInNewTab(),
            ])
            ->defaultSort('submission_date', 'desc')
            ->filters([
                SubmissionDateFilter::make(),
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'Pending' => 'Pending',
                        'Disetujui' => 'Disetujui',
                        'Ditolak' => 'Ditolak',
                        'Dibayarkan' => 'Dibayarkan',
                        'Selesai' => 'Selesai',
                    ]),
                Tables\Filters\SelectFilter::make('payment_account_id')
                    ->label('Rekening')
                    ->options(fn () => \App\Models\PaymentAccount::active()->pluck('name', 'id')),
            ])
            ->actions([
                Tables\Actions\Action::make('upload_invoice')
                    ->button()
                    ->size('xs')
                    ->icon('heroicon-o-arrow-up-circle')
                    ->color('danger')
                    ->label('Upload Nota')
                    ->action(function ($record, array $data) {
                        $file = $data['attachment'];
                        if ($file instanceof \Illuminate\Http\UploadedFile) {
                            // Validate file size (5MB max)
                            if ($file->getSize() > 5 * 1024 * 1024) {
                                throw ValidationException::withMessages([
                                    'attachment' => 'Ukuran file maksimal 5MB.',
                                ]);
                            }

                            // Validate file type
                            $allowedMimes = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
                            $extension = strtolower($file->getClientOriginalExtension());
                            if (!in_array($extension, $allowedMimes)) {
                                throw ValidationException::withMessages([
                                    'attachment' => 'Format file harus JPG, PNG, WebP, atau PDF.',
                                ]);
                            }

                            $path = $file->storeAs('expense', uniqid() . '-' . now()->format('d-m-Y') . '.' . $extension, 'public');
                            if ($path) {
                                $record->update([
                                    'attachment' => $path,
                                ]);
                            } else {
                                return back()->with('error', 'File upload failed.');
                            }
                        } else {
                            $record->update([
                                'attachment' => $data['attachment'],
                            ]);
                        }
                    })
                    ->form([
                        Forms\Components\Repeater::make('items')
                        ->label('Item Pengeluaran')
                        ->relationship('itemExpenses') // Relasi dengan model ItemExpense
                        ->schema([
                            Forms\Components\TextInput::make('name')
                            ->label('Nama Pembelian')
                            ->required(),
                
                        Forms\Components\Textarea::make('description')
                            ->label('Keterangan Pembelian')
                            ->required(),
                
                        Forms\Components\TextInput::make('price')
                            ->label('Harga')
                            ->numeric()
                            ->prefix('Rp')
                            ->required()
                            ->minValue(0)
                            ->reactive()
                            ->debounce(500)
                            ->afterStateUpdated(function ($state, callable $set, $get) {
                                $set('subtotal', $state * ($get('quantity') ?? 1));
                                $items = $get('../../items') ?? [];
                                $set('../../total_harga', collect($items)->sum(fn($item) => (float)($item['subtotal'] ?? 0)));
                            }),
                
                        Forms\Components\TextInput::make('quantity')
                            ->label('Qty')
                            ->numeric()
                            ->default(1)
                            ->required()
                            ->minValue(1)
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, $get) {
                                $set('subtotal', ($get('price') ?? 0) * $state);
                                $items = $get('../../items') ?? [];
                                $set('../../total_harga', collect($items)->sum(fn($item) => (float)($item['subtotal'] ?? 0)));
                            }),
                
                        Forms\Components\TextInput::make('subtotal')
                            ->label('Subtotal')
                            ->disabled()
                            ->dehydrated()
                            ->formatStateUsing(fn($state) => 'Rp ' . number_format($state, 0, ',', '.'))
                            ->required(),
                    ])
                    ->createItemButtonLabel('Tambah Item')
                    ->minItems(1)
                    ->maxItems(20),
                
                    Forms\Components\TextInput::make('total_harga')
                        ->label('Total Harga')
                        ->disabled()
                        ->dehydrated(true)
                        ->default(0)
                        ->formatStateUsing(fn($state) => 'Rp ' . number_format((float) $state, 0, ',', '.'))
                        ->dehydrateStateUsing(fn($state) => (float) str_replace(['Rp', '.', ','], ['', '', '.'], $state))
                        ->required(),

                        
                    Forms\Components\FileUpload::make('attachment')
                            ->label('Upload Invoice Pembayaran')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                            ->maxSize(5120) // 5MB
                            ->directory('expense/invoice/' . now()->format('Y/m/d'))
                            // Foto nota dirapikan seperti hasil scan (aslinya ikut disimpan); PDF apa adanya.
                            ->saveUploadedFileUsing(function (\Livewire\Features\SupportFileUploads\TemporaryUploadedFile $file) {
                                $data = (string) $file->get();

                                return app(\App\Services\ReceiptScanner::class)
                                    ->store($data, (new \finfo(FILEINFO_MIME_TYPE))->buffer($data), 'expense/invoice/' . now()->format('Y/m/d'))['path'];
                            })
                            ->required()
                            ->validationMessages([
                                'required' => 'Bukti pembayaran harus diunggah.',
                                'max' => 'Ukuran file maksimal 5MB.',
                                'mimes' => 'Format file harus JPG, PNG, WebP, atau PDF.',
                            ]),
                    ])
                    ->hidden(fn($record) => !empty($record->attachment) || auth()->id() !== $record->user_id),

                Tables\Actions\Action::make('convert_to_pay')
                    ->button()
                    ->size('xs')
                    ->color('warning')
                    ->label('Bayarkan Pengajuan')
                    ->action(function ($record, array $data) {
                        // Status dibaca ulang di bawah kunci baris: hidden() hanya berlaku
                        // saat halaman di-render, jadi dua orang bisa menekan bersamaan.
                        try {
                            app(\App\Services\Payout::class)->expense(
                                $record,
                                (float) $data['paid'],
                                PaymentAccount::findOrFail($data['payment_account_id']),
                                auth()->user(),
                                [
                                    'reference'      => $data['reference'],
                                    'attachment_pay' => $data['attachment_pay'] instanceof \Illuminate\Http\UploadedFile
                                        ? $data['attachment_pay']->storeAs('payments', uniqid() . '-' . now()->format('d-m-Y') . '.' . $data['attachment_pay']->getClientOriginalExtension())
                                        : $data['attachment_pay'],
                                ],
                                \Illuminate\Support\Carbon::parse($data['paid_at']),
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
                            ->maxValue(fn($record) => (float) $record->amount)
                            ->prefix('Rp')
                            ->default(fn($record) => $record->amount)
                            ->helperText(fn($record) => 'Maksimal Rp ' . number_format((float) $record->amount, 0, ',', '.') . ' sesuai pengajuan.')
                            ->formatStateUsing(fn($state) => Money::inputValue($state))
                            ->validationMessages([
                                'lte' => 'Nominal yang dibayarkan tidak boleh lebih dari jumlah pengeluaran yang diajukan.',
                                'max' => 'Nominal yang dibayarkan tidak boleh lebih dari jumlah pengeluaran yang diajukan.',
                                'min' => 'Nominal yang dibayarkan harus lebih dari nol.',
                            ]),
                        Forms\Components\TextInput::make('reference')
                            ->label('Nomor Referensi')
                            ->required(),
                        Forms\Components\FileUpload::make('attachment_pay')
                            ->label('Bukti Pembayaran')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                            ->maxSize(5120) // 5MB
                            ->directory('expense/payments/' . now()->format('Y/m/d'))
                            ->required()
                            ->validationMessages([
                                'required' => 'Bukti pembayaran harus diunggah.',
                                'max' => 'Ukuran file maksimal 5MB.',
                                'mimes' => 'Format file harus JPG, PNG, WebP, atau PDF.',
                            ]),
                        Forms\Components\Select::make('payment_account_id')
                            ->label('Pilih Rekening')
                            ->options(fn () =>
                                PaymentAccount::active()->get()->mapWithKeys(fn ($account) =>
                                    [$account->id => "{$account->name} ({$account->bank_name}) - {$account->getFormattedBalance()}"]
                                )
                            )
                            ->required()
                            ->reactive(),
                        ])
                        ->requiresConfirmation()
                        ->color('success')
                        ->icon('heroicon-o-credit-card')
                        ->hidden(fn ($record) =>
                            !auth()->user()->can('restore_expense', Expense::class) ||
                            $record->status !== 'Disetujui' ||
                            $record->status === 'Dibayarkan' ||
                            $record->status === 'Selesai' ||
                            empty($record->attachment)
                        ),

                Tables\Actions\Action::make('approve')
                    ->label('Approve')
                    ->fillForm(fn (Expense $record) => ['kas_kecil_id' => $record->kas_kecil_id])
                    ->form(fn () => KasKecil::enabled() ? [static::kasKecilField()] : [])
                    ->action(function ($record, array $data) {
                        $record->update(['status' => 'Disetujui'] + array_intersect_key($data, ['kas_kecil_id' => true]));
                    })
                    ->requiresConfirmation()
                    ->color('success')
                    ->icon('heroicon-o-check-circle')
                    ->hidden(fn($record) => !auth()->user()->can('restore_expense', Expense::class) || $record->status === 'Disetujui' || $record->status === 'Ditolak' || $record->status === 'Dibayarkan'|| $record->status === 'Selesai'),

                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->action(function ($record, array $data) {
                        $record->update([
                            'status' => 'Ditolak',
                            'rejection_reason' => $data['rejection_reason'],
                        ]);
                    })
                    ->form([
                        Forms\Components\Textarea::make('rejection_reason')
                            ->label('Alasan Penolakan')
                            ->required(),
                    ])
                    ->requiresConfirmation()
                    ->color('danger')
                    ->icon('heroicon-o-x-circle')
                    ->hidden(fn($record) => !auth()->user()->can('restore_expense', Expense::class) || $record->status === 'Disetujui' || $record->status === 'Ditolak' || $record->status === 'Dibayarkan' || $record->status === 'Selesai'),

                // Aksi lain di menu ⋮ supaya kolom aksi tidak mendorong tabel keluar layar.
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('selesai')
                        ->label('Selesaikan Expense')
                        ->action(function ($record) {
                            $record->update(['status' => 'Selesai']);
                        })
                        ->requiresConfirmation()
                        ->color('success')
                        ->icon('heroicon-o-check-circle')
                        // Hanya expense yang sudah dibayarkan. Dulu tombolnya juga muncul pada
                        // expense Pending, sehingga bisa ditutup tanpa disetujui dan dibayar.
                        ->hidden(fn($record) => !auth()->user()->can('restore_expense', Expense::class) || $record->status !== 'Dibayarkan'),

                    \App\Filament\Actions\ChangePaymentDateAction::table()
                        ->authorize(fn () => auth()->user()->can('restore_expense', Expense::class))
                        ->visible(fn (Expense $record) => in_array($record->status, ['Dibayarkan', 'Selesai'], true)),

                    // Nota yang ternyata untuk project: memakai plafon advance, bukan expense kantor.
                    Tables\Actions\Action::make('moveToAdvance')
                        ->label('Pindahkan ke project (advance)')
                        ->icon('heroicon-o-arrow-right-circle')
                        ->color('gray')
                        ->modalDescription('Nota ini menjadi realisasi advance yang dipilih dan memakai plafonnya. Expense-nya dihapus.')
                        ->form([
                            Forms\Components\Select::make('advance_id')
                                ->label('Advance')
                                ->options(fn () => KasKecil::targets()->with(['project.deal', 'realizasis.items'])->latest('id')->get()
                                    ->mapWithKeys(fn (Advance $advance) => [$advance->id => "#{$advance->id} · {$advance->projectLabel()} · sisa plafon "
                                        . Money::rupiah(max($advance->realisasiBasis() - $advance->realizedTotal(), 0))]))
                                ->searchable()
                                ->required(),
                        ])
                        ->authorize(fn () => auth()->user()->can('restore_expense') && auth()->user()->can('restore_advance'))
                        ->visible(fn (Expense $record) => KasKecil::enabled() && KasKecil::movable($record))
                        ->action(function (Expense $record, array $data) {
                            try {
                                KasKecil::moveToAdvance($record, KasKecil::targets()->findOrFail($data['advance_id']));
                            } catch (\InvalidArgumentException $e) {
                                throw ValidationException::withMessages(['mountedTableActionsData.0.advance_id' => $e->getMessage()]);
                            }

                            \Filament\Notifications\Notification::make()->title("Dipindah ke advance #{$data['advance_id']}")->success()->send();
                        }),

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
            'index' => Pages\ListExpenses::route('/'),
            'create' => Pages\CreateExpense::route('/create'),
            'edit' => Pages\EditExpense::route('/{record}/edit'),
                    'view' => Pages\ViewExpense::route('/{record}'),

        ];
    }
}
