<?php

namespace App\Services;

use App\Settings\GeneralSettings;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Tampilan bersama semua export PDF: logo, satu angka besar, batang pembagian,
 * batang per kelompok, lalu tabel rincian. Isinya disusun ReportPdfBuilder.
 */
class ReportPdf
{
    /** Warna bagian batang, berurutan. */
    public const COLORS = ['#27aae1', '#fbb81c'];

    /**
     * @param  array<int, array<string, mixed>>  $sections  lihat ReportPdfBuilder; tiap bagian mulai di halaman baru
     */
    public static function make(array $sections, string $footer): DomPdf
    {
        // 2.000 baris butuh sekitar 300 MB dan belasan detik.
        ini_parse_quantity(ini_get('memory_limit')) > 0 && ini_parse_quantity(ini_get('memory_limit')) < 1024 ** 3 && ini_set('memory_limit', '1G');
        set_time_limit(180);

        // DomPDF menyimpan font di sini; storage/ tidak ikut deploy, jadi foldernya bisa belum ada.
        File::ensureDirectoryExists(config('dompdf.options.font_dir'));

        $pdf = Pdf::loadView('pdf.report', [
            'sections' => $sections,
            'logo'     => self::logo(),
            'date'     => 'Per ' . now()->locale('id')->translatedFormat('j M Y'),
        ])->setPaper('a4')->setOption('enable_font_subsetting', true);

        $pdf->render();

        $pdf->getDomPDF()->getCanvas()->page_script(function (int $page, int $pages, Canvas $canvas, FontMetrics $fonts) use ($footer) {
            $font  = $fonts->getFont('Figtree', 'normal');
            $label = "{$page} / {$pages}";
            $y     = $canvas->get_height() - 34;
            $color = [0.42, 0.45, 0.5];

            $canvas->text(43, $y, $footer, $font, 8, $color);
            $canvas->text($canvas->get_width() - 43 - $fonts->getTextWidth($label, $font, 8), $y, $label, $font, 8, $color);
        });

        return $pdf;
    }

    /** Logo invoice, atau logo aplikasi, sebagai data URI. */
    private static function logo(): ?string
    {
        $settings = app(GeneralSettings::class);

        foreach ([$settings->inv_logo, $settings->brand_logo] as $path) {
            if (is_string($path) && $path !== '' && Storage::disk('public')->exists($path)) {
                return self::shrink(Storage::disk('public')->get($path));
            }
        }

        return null;
    }

    /** Logo asli bisa ribuan piksel dan memperlambat DomPDF beberapa detik; 160 px sudah tajam untuk dicetak. */
    private static function shrink(string $bytes): ?string
    {
        if (! $image = @imagecreatefromstring($bytes)) {
            return null;
        }

        if (imagesy($image) > 160) {
            imagepalettetotruecolor($image);
            imagealphablending($image, false);
            $image = imagescale($image, (int) round(imagesx($image) * 160 / imagesy($image)), 160);
        }

        imagesavealpha($image, true);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,' . base64_encode(ob_get_clean());
    }
}
