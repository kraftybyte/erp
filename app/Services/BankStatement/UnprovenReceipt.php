<?php

namespace App\Services\BankStatement;

use App\Exceptions\PayoutException;
use App\Models\Advance;
use App\Models\UnprovenPayment;
use App\Models\User;
use App\Services\AdvanceParallel;
use App\Services\RealisasiService;
use App\Services\ReceiptScanner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Struk yang diunggah di Pembayaran tanpa bukti: disimpan sebagai expense yang
 * sudah dibayar atau nota advance, sekaligus mencatat mutasinya. Nominal nota =
 * nominal transfer. Gagal di langkah mana pun tidak meninggalkan apa pun.
 */
class UnprovenReceipt
{
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public function __construct(private MutationRecorder $recorder, private RealisasiService $realisasi, private ReceiptScanner $scanner) {}

    /** @return array<int, string> advance yang masih bisa menerima nota */
    public static function advances(): array
    {
        return AdvanceParallel::whereRealizable(Advance::with('project.deal'), [Advance::STATUS_DIBAYARKAN, Advance::STATUS_REALIZED_USER])
            ->latest('id')->get()
            ->mapWithKeys(fn (Advance $advance) => [$advance->id => "#{$advance->id} · {$advance->projectLabel()} · " . Str::limit((string) $advance->keterangan_advance, 50)])
            ->all();
    }

    /**
     * @param  array{file: \Illuminate\Http\UploadedFile, as: string, name: string, receipt_date: string, category?: ?string, advance_id?: mixed}  $data
     * @return string  "expense #12" atau "advance #7"
     *
     * @throws PayoutException|InvalidArgumentException
     */
    public function record(UnprovenPayment $payment, User $by, array $data): string
    {
        $advance = $data['as'] === 'advance' ? Advance::findOrFail($data['advance_id']) : null;
        $content = (string) $data['file']->get();
        $mime    = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);

        if (! in_array($mime, self::TYPES, true)) {
            throw new InvalidArgumentException('File struk harus JPG, PNG, WebP, atau PDF.');
        }

        $kept = $this->scanner->store($content, $mime, $advance ? "realisasi/{$advance->id}" : 'expense/invoice/' . now()->format('Y/m/d'));

        try {
            return DB::transaction(function () use ($payment, $by, $data, $advance, $kept) {
                $target = $advance
                    ? $this->nota($payment, $by, $data, $advance, $kept)
                    : [
                        'type'         => 'new_expense',
                        'category'     => $data['category'],
                        'description'  => $data['name'],
                        'amount'       => (float) $payment->amount,
                        'receipt_date' => $data['receipt_date'],
                        'attachment'   => $kept['path'],
                    ];

                $outcome = $this->recorder->record($payment->paymentAccount, $by, [['row' => $payment->row(), 'targets' => [$target]]], (string) Str::uuid());

                if ($outcome['failed']) {
                    throw new PayoutException($outcome['failed'][0]['reason']);
                }

                return $advance ? "advance #{$advance->id}" : "expense #{$outcome['recorded'][0]['targets'][0]['id']}";
            });
        } catch (Throwable $e) {
            ReceiptScanner::delete($kept['path']);

            throw $e;
        }
    }

    private function nota(UnprovenPayment $payment, User $by, array $data, Advance $advance, array $kept): array
    {
        $batch = $this->realisasi->createBatch($advance, [
            'uploaded_by'  => $by->id,
            'notes'        => Str::limit('Transfer ' . $payment->mutation_date->format('d/m/Y') . ': ' . $payment->description, 250, ''),
            'kas_kecil_id' => null, // Dibayar dari rekening bank, bukan Kas Kecil.
        ], [[
            'name'         => $data['name'],
            'quantity'     => 1,
            'price'        => (float) $payment->amount,
            'receipt_date' => $data['receipt_date'],
        ]], [[
            'original_name' => $data['file']->getClientOriginalName(),
            'filepath'      => $kept['path'],
            'filesize'      => $kept['size'],
            'mime_type'     => $kept['mime'],
        ]]);
        $item = $batch->items()->firstOrFail();

        // Advance belum dibayar di depan: transfer inilah pembayarannya, juga saat setting Kas Kecil mati.
        if ($advance->fresh()->paysParallel()) {
            $item->update(['bank_account_id' => $payment->payment_account_id]);
        }

        return ['type' => 'nota', 'id' => $item->id, 'amount' => (float) $payment->amount, 'what' => "Nota advance #{$advance->id} · {$data['name']}"];
    }
}
