<?php

namespace App\Filament\Resources\AdvanceResource\Pages;

use App\Filament\Resources\AdvanceResource;
use App\Helpers\ClientLabel;
use App\Models\Advance;
use App\Models\Realisasi;
use App\Models\RealisasiItem;
use App\Models\RealisasiFile;
use App\Exceptions\PayoutException;
use App\Models\PaymentAccount;
use App\Services\AdvanceParallel;
use App\Services\Payout;
use App\Services\KasKecil;
use App\Services\RealisasiService;
use App\Services\ReceiptScanner;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Resources\Pages\Page;
use Filament\Notifications\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;

class RealisasiAdvance extends Page
{
    use WithFileUploads;

    protected static string $resource = \App\Filament\Resources\AdvanceResource::class;

    public Advance $record;
    /** @var UploadedFile[] */
    public $uploadedFiles = [];
    public bool $showBatchModal = false;
    public bool $showReturnModal = false;
    public string $batchNotes = '';
    /** @var array<int, array<string, mixed>> */
    public $batchItems = [];

    /** Batch yang sedang diubah lewat modal yang sama; null = tambah batch baru. */
    public ?int $editingBatchId = null;
    /** @var array<int, array{id: int, original_name: string, is_image: bool}> bukti lama batch yang diubah */
    public array $batchFiles = [];
    /** @var int[] bukti lama yang dibuang saat disimpan */
    public array $removedFileIds = [];
    /** Kas Kecil yang membayar batch ini; kosong = dibayar terpisah (hanya Finance yang memilih). */
    public ?string $batchBox = null;

    /** @var array<string, bool> file unggahan yang tanggalnya sudah dibaca AI */
    public array $readFiles = [];
    /** @var UploadedFile|null */
    public $returnAttachment = null;
    /** @var array<int, array<string, mixed>> */
    public $batches = [];
    public float $totalRealisasi = 0;
    public float $remaining = 0;
    public float $overrun = 0;
    public float $progressPercentage = 0;
    public string $status = '';
    public string $statusMessage = '';

    protected static string $view = 'filament.pages.advance-realisasi';

    /*
    | Nota realisasi dan bukti pengembalian disimpan di disk public (bisa dibuka
    | lewat /storage), jadi hanya gambar atau PDF yang boleh masuk. Aturan mimes
    | memeriksa isi file, bukan nama atau ekstensi kiriman browser.
    */
    private const FILE_RULE = 'file|mimes:jpg,jpeg,png,webp,pdf|max:5120';

    public function mount(Advance $record): void
    {
        // Halaman ini hanya memeriksa izin melihat daftar advance; advance-nya
        // sendiri harus boleh dilihat (pemilik, atau Finance/Director/super_admin).
        abort_unless(AdvanceResource::canView($record), 403);

        $this->record = $record;
        $this->refreshStats();
    }

    /**
     * Advance sudah dicairkan (atau Disetujui untuk bayar paralel) dan belum
     * ditutup: realisasinya masih berjalan.
     */
    private function isOpen(): bool
    {
        return AdvanceParallel::isOpen($this->record->refresh());
    }

    private function isFinance(): bool
    {
        return (bool) auth()->user()?->can('restore_advance');
    }

    /**
     * Boleh menambah atau mengubah realisasi advance ini: pemiliknya atau
     * Finance/Director/super_admin, hanya setelah dicairkan dan sebelum
     * ditutup. Pemilik tidak bisa mengubah lagi setelah Siap Diselesaikan.
     */
    private function canChangeRealisasi(): bool
    {
        if (! $this->isOpen()) {
            return false;
        }

        if ($this->isFinance()) {
            return true;
        }

        return auth()->id() === $this->record->user_id && $this->record->status !== Advance::STATUS_READY_TO_CLOSE;
    }

    /**
     * Tindakan Finance (pengembalian, persetujuan kelebihan, penyelesaian) hanya
     * untuk advance yang sudah dicairkan dan belum ditutup. Dulu tombolnya tetap
     * bekerja pada advance yang belum dibayar atau sudah Selesai.
     */
    private function refuseClosed(): bool
    {
        if ($this->isOpen()) {
            return false;
        }

        Notification::make()
            ->title('Advance ini tidak sedang direalisasi')
            ->body('Tindakan ini hanya untuk advance yang sudah dicairkan dan belum diselesaikan.')
            ->warning()
            ->send();

        return true;
    }

    /**
     * Klien dan project saja; keterangan advance bisa sangat panjang (spesifikasi
     * lengkap pekerjaan), jadi tidak ditaruh di judul halaman.
     */
    public function getSubheading(): ?string
    {
        return $this->record->project ? ClientLabel::project($this->record->project) : 'Tanpa project';
    }

    protected function getHeaderActions(): array
    {
        $over      = fn () => $this->status === 'over_run';
        $approved  = fn () => (bool) $this->record->overrun_approved_by;
        $financeOk = fn () => $this->isFinance() && AdvanceParallel::isOpen($this->record);

        return [
            Action::make('view')
                ->label('Lihat Advance')
                ->color('gray')
                ->url(fn () => AdvanceResource::getUrl('view', ['record' => $this->record])),

            Action::make('approveOverrun')
                ->label('Setujui Kelebihan')
                ->color('primary')
                ->icon('heroicon-o-check-badge')
                ->visible(fn () => $financeOk() && $over() && ! $approved())
                ->requiresConfirmation()
                ->modalHeading('Setujui kelebihan realisasi?')
                ->modalDescription(fn () => 'Realisasi melebihi advance Rp ' . number_format($this->overrun, 0, ',', '.') . '. Setelah disetujui, advance bisa diselesaikan'
                    . ($this->record->paysParallel() ? ' setelah kelebihannya dibayar.' : '.'))
                ->modalSubmitActionLabel('Setujui')
                ->action(fn () => $this->approveOverrun()),

            // Bayar paralel: Finance membayar realisasi yang sudah masuk, bertahap.
            Action::make('pay')
                ->label(fn () => 'Bayar ' . $this->rupiahShort(AdvanceParallel::suggested($this->record)))
                ->color('warning')
                ->icon('heroicon-o-banknotes')
                ->visible(fn () => $financeOk() && $this->record->paysParallel() && $this->record->status !== Advance::STATUS_DISETUJUI
                    && AdvanceParallel::payable($this->record) > 0 && in_array($this->status, ['unpaid', 'over_run'], true))
                ->modalHeading('Bayar realisasi advance')
                ->modalDescription(fn () => 'Sudah dibayar Rp ' . number_format((float) $this->record->paid, 0, ',', '.')
                    . ' · realisasi Rp ' . number_format($this->totalRealisasi, 0, ',', '.')
                    . ' · disetujui Rp ' . number_format((float) $this->record->amount, 0, ',', '.') . '.')
                ->form([
                    Forms\Components\DatePicker::make('paid_at')->label('Tanggal bayar')->default(now())->maxDate(now())->required(),
                    Forms\Components\TextInput::make('amount')
                        ->label('Nominal')
                        ->numeric()
                        ->prefix('Rp')
                        ->required()
                        ->minValue(1)
                        ->default(fn () => AdvanceParallel::suggested($this->record))
                        ->maxValue(fn () => AdvanceParallel::payable($this->record))
                        ->helperText(fn () => 'Maksimal Rp ' . number_format(AdvanceParallel::payable($this->record), 0, ',', '.') . '.'),
                    Forms\Components\Select::make('payment_account_id')
                        ->label('Dari rekening')
                        ->options(fn () => PaymentAccount::active()->orderBy('name')->pluck('name', 'id'))
                        ->default(fn () => $this->record->payment_account_id)
                        ->required(),
                    Forms\Components\TextInput::make('reference_number')->label('Nomor referensi')->placeholder('Opsional'),
                ])
                ->action(fn (array $data) => $this->pay($data)),

            Action::make('return')
                ->label('Catat Pengembalian Sisa')
                ->color('gray')
                ->icon('heroicon-o-arrow-uturn-left')
                ->visible(fn () => $financeOk() && $this->status === 'under_run')
                ->action(fn () => $this->openReturnModal()),

            Action::make('finish')
                ->label('Selesaikan Advance')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->visible(fn () => $financeOk() && ($this->status === 'exact_match' || ($over() && $approved())))
                ->requiresConfirmation()
                ->modalHeading('Selesaikan advance ini?')
                ->modalDescription('Status menjadi Selesai dan realisasinya tidak bisa diubah lagi.')
                ->modalSubmitActionLabel('Selesaikan')
                ->action(fn () => $this->finishAdvance()),

            Action::make('addBatch')
                ->label('Tambah Batch')
                ->icon('heroicon-o-plus')
                ->visible(fn () => $this->canChangeRealisasi() && $this->record->canRealisasi())
                ->action(fn () => $this->openBatchModal()),
        ];
    }

    protected function getViewData(): array
    {
        $record = $this->record;

        return [
            'requester'  => $record->user?->fullName ?? $record->user?->name ?? '-',
            'paidAt'     => $record->paid_at ?? $record->updated_at,
            'canAdd'     => $this->canChangeRealisasi() && $record->canRealisasi(),
            'canDelete'  => $this->isFinance() && AdvanceParallel::isOpen($record),
            'canEdit'    => $this->canChangeRealisasi(),
            'parallel'   => $record->paysParallel() || ($record->status === Advance::STATUS_DISETUJUI && AdvanceParallel::allows($record)),
            'statusNote' => $this->statusNote(),
            'boxOptions' => $this->showBatchModal ? $this->boxOptions() : [],
        ];
    }

    /**
     * Keadaan realisasi dan langkah berikutnya, dalam kalimat biasa. Null bila
     * belum ada batch: bagian kosong di bawahnya sudah menjelaskannya.
     *
     * @return array{color: string, title: string, body: string}|null
     */
    private function statusNote(): ?array
    {
        $rupiah = fn (float $amount) => 'Rp ' . number_format(abs($amount), 0, ',', '.');

        return match (true) {
            $this->record->status === Advance::STATUS_SELESAI => [
                'color' => 'success', 'title' => 'Advance selesai',
                'body'  => 'Realisasi sudah ditutup Finance dan tidak bisa diubah lagi.',
            ],
            ! AdvanceParallel::isOpen($this->record) => [
                'color' => 'gray', 'title' => 'Advance belum dicairkan',
                'body'  => 'Realisasi bisa diisi setelah advance berstatus Dibayarkan.',
            ],
            $this->batches === [] && $this->record->status === Advance::STATUS_DISETUJUI => [
                'color' => 'info', 'title' => 'Bayar paralel: belum dibayar',
                'body'  => 'Struk pembelian bisa langsung dicatat sebagai realisasi. Finance membayar sesuai realisasi, sekaligus atau bertahap.',
            ],
            $this->batches === [] => null,
            $this->status === 'unpaid' => [
                'color' => 'warning', 'title' => 'Realisasi ' . $rupiah($this->remaining) . ' belum dibayar',
                'body'  => 'Finance tinggal membayarkannya ke pengaju lewat tombol Bayar; setelah itu advance bisa diselesaikan.',
            ],
            $this->status === 'exact_match' => [
                'color' => 'success', 'title' => 'Realisasi pas dengan advance',
                'body'  => 'Tidak ada sisa maupun kelebihan. Finance tinggal menyelesaikan advance ini.',
            ],
            $this->status === 'over_run' && $this->record->overrun_approved_by => [
                'color' => 'success', 'title' => 'Kelebihan ' . $rupiah($this->remaining) . ' sudah disetujui',
                'body'  => 'Finance tinggal menyelesaikan advance ini.',
            ],
            $this->status === 'over_run' => [
                'color' => 'warning', 'title' => 'Realisasi melebihi advance ' . $rupiah($this->overrun),
                'body'  => 'Menunggu persetujuan Finance. Batch baru ditahan sampai kelebihannya disetujui.'
                    . (collect($this->batches)->contains(fn ($batch) => $batch['kas_kecil']) ? ' Nota yang melewati plafon belum dipotong dari Kas Kecil.' : ''),
            ],
            default => [
                'color' => 'info', 'title' => 'Sisa ' . $rupiah($this->remaining) . ' belum direalisasi',
                'body'  => 'Tambahkan batch untuk pengeluaran berikutnya, atau kembalikan sisanya ke Finance.',
            ],
        };
    }

    /**
     * Pilihan Kas Kecil di modal batch: hanya Finance, dan hanya untuk advance
     * yang tidak dibayar di depan.
     *
     * @return array<int, string>
     */
    private function boxOptions(): array
    {
        $plafon = $this->record->paysParallel() || $this->record->status === Advance::STATUS_DISETUJUI;

        // Kas Kecil batch yang sedang diubah tetap ada walau sudah dinonaktifkan atau settingnya dimatikan.
        $current = $this->editingBatchId ? Realisasi::with('kasKecil')->where('advance_id', $this->record->id)->find($this->editingBatchId)?->kasKecil : null;

        return $this->isFinance() && $plafon && (KasKecil::enabled() || $current)
            ? KasKecil::options() + ($current ? [$current->id => $current->name] : [])
            : [];
    }

    private function refuseChange(): void
    {
        Notification::make()
            ->title('Tidak bisa diubah')
            ->body('Realisasi advance ini hanya bisa diubah pemiliknya atau Finance, setelah dicairkan dan sebelum diselesaikan.')
            ->danger()
            ->icon('heroicon-o-shield-exclamation')
            ->send();
    }

    /**
     * Validasi file upload; bila ditolak, beri tahu lewat notifikasi (halaman
     * ini tidak menampilkan pesan error per field) lalu hentikan prosesnya.
     */
    private function validateFiles(array $rules): void
    {
        try {
            $this->validate($rules);
        } catch (ValidationException $e) {
            Notification::make()
                ->title('File tidak diterima')
                ->body('Hanya gambar (JPG, PNG, WebP) atau PDF, maksimal 5 MB per file.')
                ->danger()
                ->send();

            throw $e;
        }
    }

    public function refreshStats(): void
    {
        $service = new RealisasiService();
        $this->totalRealisasi = $service->getTotalRealisasi($this->record);
        $this->remaining = (float) $this->record->paid - $this->totalRealisasi;
        $this->progressPercentage = $service->getProgressPercentage($this->record);
        $this->batches = $service->batchesForDisplay($this->record);
        $evaluation = $service->evaluateStatus($this->record);
        $this->status = $evaluation['status'];
        $this->overrun = (float) $evaluation['overrun'];
        $this->statusMessage = $evaluation['message'];
    }

    public function openBatchModal(): void
    {
        $this->reset(['batchNotes', 'uploadedFiles', 'batchItems', 'readFiles', 'editingBatchId', 'batchFiles', 'removedFileIds']);
        $this->batchItems = [self::emptyItem()];
        $this->batchBox = ((string) KasKecil::defaultFor(auth()->user())?->id) ?: null;
        $this->showBatchModal = true;
        $this->dispatch('open-modal', id: 'realisasi-batch');
    }

    public function closeBatchModal(): void
    {
        $this->showBatchModal = false;
        $this->reset(['batchNotes', 'uploadedFiles', 'batchItems', 'editingBatchId', 'batchFiles', 'removedFileIds']);
        $this->dispatch('close-modal', id: 'realisasi-batch');
    }

    /**
     * Modal batch dalam mode ubah: tulisan (catatan, nama, keterangan, tanggal
     * struk) dan bukti (buang yang lama, tambah yang baru). Qty dan harga tetap.
     */
    public function openEditBatch(int $batchId): void
    {
        if (! $this->canChangeRealisasi()) {
            $this->refuseChange();

            return;
        }

        $batch = Realisasi::with('items.files')->where('advance_id', $this->record->id)->findOrFail($batchId);

        $this->reset(['uploadedFiles', 'readFiles', 'removedFileIds']);
        $this->editingBatchId = $batch->id;
        $this->batchNotes     = (string) $batch->notes;
        $this->batchBox       = ((string) $batch->kas_kecil_id) ?: null;
        $this->batchItems     = $batch->items->map(fn (RealisasiItem $item) => [
            'id'           => $item->id,
            'name'         => $item->name,
            'description'  => (string) $item->description,
            'quantity'     => (float) $item->quantity,
            'price'        => (float) $item->price,
            'receipt_date' => $item->receipt_date?->toDateString(),
            'receipt_time' => $item->receipt_time ? substr($item->receipt_time, 0, 5) : null,
            'date_ai'      => false,
        ])->all();
        $this->batchFiles = $batch->items->flatMap->files->map(fn (RealisasiFile $file) => [
            'id' => $file->id, 'original_name' => $file->original_name, 'is_image' => $file->isImage(),
        ])->values()->all();
        $this->showBatchModal = true;
        $this->dispatch('open-modal', id: 'realisasi-batch');
    }

    public function removeBatchFile(int $fileId): void
    {
        $this->removedFileIds[] = $fileId;
    }

    public function removeUploadedFile(int $index): void
    {
        unset($this->uploadedFiles[$index]);
        $this->uploadedFiles = array_values($this->uploadedFiles);
    }

    public function openReturnModal(): void
    {
        $this->returnAttachment = null;
        $this->showReturnModal = true;
        $this->dispatch('open-modal', id: 'realisasi-return');
    }

    public function closeReturnModal(): void
    {
        $this->showReturnModal = false;
        $this->returnAttachment = null;
        $this->dispatch('close-modal', id: 'realisasi-return');
    }

    public function addBatchItem(): void
    {
        $this->batchItems[] = self::emptyItem();
    }

    /** receipt_date: tanggal pembelian di struk; date_ai: diisi dari bacaan AI. */
    private static function emptyItem(): array
    {
        return ['name' => '', 'description' => '', 'quantity' => 1, 'price' => null, 'receipt_date' => null, 'receipt_time' => null, 'date_ai' => false];
    }

    /**
     * Begitu bukti diunggah, AI membaca tanggal pembelian di struk, invoice,
     * atau bukti bayar dan mengisinya ke item pertama yang tanggalnya masih
     * kosong. Realisasi sering dikirim jauh setelah uangnya dipakai, jadi
     * tanggal kirim tidak menunjukkan kapan pembelian itu dibayar.
     */
    public function updatedUploadedFiles(): void
    {
        $parser = app(\App\Services\Telegram\SubmissionParser::class);

        foreach ((array) $this->uploadedFiles as $file) {
            if (! $file instanceof UploadedFile || isset($this->readFiles[$file->getFilename()])) {
                continue;
            }

            $this->readFiles[$file->getFilename()] = true;
            $mime = (string) $file->getMimeType();

            if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true) || $file->getSize() > 5 * 1024 * 1024) {
                continue;
            }

            $read = $parser->readReceipt(['mime' => $mime, 'data' => (string) $file->get()]);
            $date = RealisasiService::receiptDate($read['date'] ?? null);

            foreach ($this->batchItems as $index => $item) {
                if ($date && empty($item['receipt_date'])) {
                    $this->batchItems[$index]['receipt_date'] = $date;
                    $this->batchItems[$index]['receipt_time'] = $read['time'] ?? null;
                    $this->batchItems[$index]['date_ai']      = true;

                    break;
                }
            }
        }
    }

    public function removeBatchItem(int $index): void
    {
        if (count($this->batchItems) > 1) {
            unset($this->batchItems[$index]);
            $this->batchItems = array_values($this->batchItems);
        }
    }

    public function saveBatch(): void
    {
        if (! $this->canChangeRealisasi()) {
            $this->refuseChange();

            return;
        }

        if ($this->editingBatchId) {
            $this->updateBatch();

            return;
        }

        $validItems = array_filter($this->batchItems, fn($item) => !empty($item['name']) && $item['price'] > 0);

        if (empty($validItems)) {
            Notification::make()
                ->title('Belum ada item')
                ->body('Minimal harus ada 1 item dengan nama dan harga yang valid.')
                ->warning()
                ->icon('heroicon-o-exclamation-circle')
                ->send();
            return;
        }

        $this->validateFiles(['uploadedFiles.*' => self::FILE_RULE]);

        $stored = [];

        try {
            DB::transaction(function () use (&$stored) {
                $files = $this->storeUploads($stored);

                $items = [];
                foreach ($this->batchItems as $item) {
                    if (!empty($item['name']) && $item['price'] > 0) {
                        $items[] = [
                            'name' => $item['name'],
                            'description' => $item['description'] ?? '',
                            'quantity' => $item['quantity'] ?? 1,
                            'price' => $item['price'],
                            'receipt_date' => $item['receipt_date'] ?? null,
                            'receipt_time' => $item['receipt_time'] ?? null,
                        ];
                    }
                }

                $service = new RealisasiService();
                $service->createBatch(
                    $this->record,
                    ['notes' => $this->batchNotes] + ($this->boxOptions() ? ['kas_kecil_id' => $this->batchBox] : []),
                    $items,
                    $files
                );
            });

            $this->closeBatchModal();
            $this->refreshStats();

            Notification::make()
                ->title('Batch tersimpan')
                ->body('Total realisasi dan sisa advance sudah diperbarui.')
                ->success()
                ->icon('heroicon-o-check-circle')
                ->send();
        } catch (\Exception $e) {
            ReceiptScanner::delete($stored);

            Notification::make()
                ->title('Batch gagal disimpan')
                ->body($e->getMessage())
                ->danger()
                ->icon('heroicon-o-x-circle')
                ->send();
        }
    }

    private function updateBatch(): void
    {
        $items = collect($this->batchItems)->filter(fn ($item) => ! empty($item['id']));

        if ($items->contains(fn ($item) => blank($item['name'] ?? null))) {
            Notification::make()->title('Nama item wajib diisi')->warning()->send();

            return;
        }

        $this->validateFiles(['uploadedFiles.*' => self::FILE_RULE]);

        $stored = [];

        try {
            $batch = Realisasi::where('advance_id', $this->record->id)->findOrFail($this->editingBatchId);
            (new RealisasiService())->updateBatch(
                $batch,
                $this->batchNotes,
                $items->mapWithKeys(fn ($item) => [(int) $item['id'] => [
                    'name'         => trim($item['name']),
                    'description'  => $item['description'] ?? null,
                    'receipt_date' => $item['receipt_date'] ?? null,
                    'receipt_time' => $item['receipt_time'] ?? null,
                ]])->all(),
                $this->storeUploads($stored),
                array_map('intval', $this->removedFileIds),
                $this->boxOptions() ? ((int) $this->batchBox ?: null) : false,
            );
            $this->record->refresh();

            $this->closeBatchModal();
            $this->refreshStats();

            Notification::make()->title('Batch #' . $batch->batch_number . ' diperbarui')->success()->icon('heroicon-o-check-circle')->send();
        } catch (\Exception $e) {
            ReceiptScanner::delete($stored);

            Notification::make()->title('Batch gagal diperbarui')->body($e->getMessage())->danger()->icon('heroicon-o-x-circle')->send();
        }
    }

    /**
     * Simpan file unggahan (foto struk dirapikan seperti hasil scan; aslinya
     * ikut disimpan). $stored menampung path-nya untuk dibersihkan bila gagal.
     *
     * @return array<int, array{original_name: string, filepath: string, filesize: int, mime_type: string}>
     */
    private function storeUploads(array &$stored): array
    {
        $files = [];

        foreach ($this->uploadedFiles as $file) {
            $data = (string) $file->get();
            $kept = app(ReceiptScanner::class)->store($data, (new \finfo(FILEINFO_MIME_TYPE))->buffer($data), 'realisasi/' . $this->record->id);
            $stored[] = $kept['path'];
            $files[] = [
                'original_name' => $file->getClientOriginalName(),
                'filepath'      => $kept['path'],
                'filesize'      => $kept['size'],
                'mime_type'     => $kept['mime'],
            ];
        }

        return $files;
    }

    public function deleteBatch(int $batchId): void
    {
        // Hanya Finance/Director/super_admin, dan hanya selama advance belum ditutup.
        if (! $this->isFinance() || $this->refuseClosed()) {
            Notification::make()
                ->title('Tidak punya izin')
                ->body('Hanya Finance, Director, atau Super Admin yang dapat menghapus batch.')
                ->danger()
                ->icon('heroicon-o-shield-exclamation')
                ->send();
            return;
        }

        try {
            $batch = Realisasi::where('advance_id', $this->record->id)->findOrFail($batchId);
            $service = new RealisasiService();
            $service->deleteBatch($batch);
            $this->record->refresh();
            $this->refreshStats();

            Notification::make()
                ->title('Batch dihapus')
                ->body('Total realisasi dan sisa advance sudah diperbarui.')
                ->success()
                ->icon('heroicon-o-check-circle')
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Batch gagal dihapus')
                ->body($e->getMessage())
                ->danger()
                ->icon('heroicon-o-x-circle')
                ->send();
        }
    }

    public function processReturn(): void
    {
        $service = new RealisasiService();

        // Hak akses dicek sebelum file apa pun disimpan.
        if (! $service->canUserProcessReturn()) {
            Notification::make()
                ->title('Tidak punya izin')
                ->body('Hanya Finance, Director, atau Super Admin yang dapat memproses return.')
                ->danger()
                ->icon('heroicon-o-shield-exclamation')
                ->send();
            return;
        }

        if ($this->refuseClosed()) {
            return;
        }

        if (!$this->returnAttachment) {
            Notification::make()
                ->title('Gagal')
                ->body('Unggah bukti transfer pengembaliannya dulu.')
                ->warning()
                ->icon('heroicon-o-exclamation-circle')
                ->send();
            return;
        }

        $this->validateFiles(['returnAttachment' => self::FILE_RULE]);

        $attachmentPath = null;

        try {
            // Nama acak dengan ekstensi dari isi file, bukan dari nama kiriman browser.
            $attachmentPath = $this->returnAttachment->store('returns/' . $this->record->id, 'public');

            $service->processReturn($this->record, $attachmentPath);

            Notification::make()
                ->title('Pengembalian tercatat')
                ->body('Rp ' . number_format($this->remaining, 0, ',', '.') . ' telah dicatat sebagai return dan saldo sudah dikembalikan.')
                ->success()
                ->icon('heroicon-o-check-circle')
                ->send();

            $this->closeReturnModal();
            $this->refreshStats();
        } catch (\Exception $e) {
            if ($attachmentPath) {
                Storage::disk('public')->delete($attachmentPath);
            }

            Notification::make()
                ->title('Pengembalian gagal dicatat')
                ->body($e->getMessage())
                ->danger()
                ->icon('heroicon-o-x-circle')
                ->send();
        }
    }

    public function approveOverrun(): void
    {
        if ($this->refuseClosed()) {
            return;
        }

        // Disetujui dua kali dulu mengembalikan status ke "Sedang di-Realisasi User".
        if ($this->record->overrun_approved_by) {
            Notification::make()->title('Kelebihan ini sudah disetujui')->warning()->send();

            return;
        }

        try {
            $service = new RealisasiService();
            $service->approveOverrun($this->record);
            $this->record->refresh();
            $this->refreshStats();

            Notification::make()
                ->title('Kelebihan disetujui')
                ->body('Advance ini sekarang bisa diselesaikan.')
                ->success()
                ->icon('heroicon-o-check-circle')
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Kelebihan gagal disetujui')
                ->body($e->getMessage())
                ->danger()
                ->icon('heroicon-o-x-circle')
                ->send();
        }
    }

    /**
     * Bayar paralel: catat pembayaran realisasi (Payout, jalur yang sama dengan
     * tombol Bayarkan di daftar advance dan mutasi rekening).
     */
    public function pay(array $data): void
    {
        if (! $this->isFinance() || $this->refuseClosed()) {
            return;
        }

        try {
            app(Payout::class)->advance(
                $this->record,
                (float) $data['amount'],
                PaymentAccount::findOrFail($data['payment_account_id']),
                auth()->user(),
                ['reference_number' => $data['reference_number'] ?? null],
                \Illuminate\Support\Carbon::parse($data['paid_at']),
            );
        } catch (PayoutException $e) {
            Notification::make()->title('Pembayaran gagal dicatat')->body($e->getMessage())->danger()->send();

            return;
        }

        $this->record->refresh();
        $this->refreshStats();

        Notification::make()
            ->title('Pembayaran dicatat')
            ->body('Total dibayar Rp ' . number_format((float) $this->record->paid, 0, ',', '.') . '. Pengaju sudah diberi tahu.')
            ->success()
            ->send();
    }

    private function rupiahShort(float $amount): string
    {
        return 'Rp ' . number_format($amount, 0, ',', '.');
    }

    public function finishAdvance(): void
    {
        if ($this->refuseClosed()) {
            return;
        }

        try {
            $service = new RealisasiService();
            $service->finishAdvance($this->record);
            $this->record->refresh();
            $this->refreshStats();

            Notification::make()
                ->title('Advance diselesaikan')
                ->body('Status berubah menjadi Selesai.')
                ->success()
                ->icon('heroicon-o-check-circle')
                ->send();

            $this->redirect('/admin/advances', navigate: true);
        } catch (\Exception $e) {
            Notification::make()
                ->title('Advance gagal diselesaikan')
                ->body($e->getMessage())
                ->danger()
                ->icon('heroicon-o-x-circle')
                ->send();
        }
    }

    public function deleteFile(int $fileId): void
    {
        if (! $this->canChangeRealisasi()) {
            $this->refuseChange();

            return;
        }

        try {
            // Hanya file milik advance yang sedang dibuka.
            $file = RealisasiFile::whereHas('realizedItem.realizasi', fn ($q) => $q->where('advance_id', $this->record->id))->findOrFail($fileId);
            $service = new RealisasiService();
            $service->deleteFile($file);
            $this->refreshStats();

            Notification::make()
                ->title('File berhasil dihapus')
                ->success()
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Gagal menghapus file')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function updateItem(int $itemId, string $name, ?string $description, int $quantity, float $price): void
    {
        if (! $this->canChangeRealisasi()) {
            $this->refuseChange();

            return;
        }

        try {
            // Hanya item milik advance yang sedang dibuka.
            $item = RealisasiItem::whereHas('realizasi', fn ($q) => $q->where('advance_id', $this->record->id))->findOrFail($itemId);
            $service = new RealisasiService();
            $service->updateItem($item, [
                'name' => $name,
                'description' => $description,
                'quantity' => $quantity,
                'price' => $price,
            ]);
            $this->refreshStats();

            Notification::make()
                ->title('Item diperbarui')
                ->body('Item realization telah diperbarui.')
                ->success()
                ->icon('heroicon-o-check-circle')
                ->send();
        } catch (\Exception $e) {
            Notification::make()
                ->title('Item gagal diperbarui')
                ->body($e->getMessage())
                ->danger()
                ->icon('heroicon-o-x-circle')
                ->send();
        }
    }
}