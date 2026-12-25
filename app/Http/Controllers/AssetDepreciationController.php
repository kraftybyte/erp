<?php

namespace App\Http\Controllers;

use App\Services\AssetDepreciation;
use App\Services\ReportPdfBuilder;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AssetDepreciationController extends Controller
{
    public function __invoke(AssetDepreciation $depreciation, int $tahun): BinaryFileResponse|Response
    {
        abort_unless(AssetDepreciation::visibleTo(auth()->user()), 403);

        if (request('format') === 'pdf') {
            return app(ReportPdfBuilder::class)->depreciation($tahun)->download("penyusutan-aset-{$tahun}.pdf");
        }

        return response()
            ->download($depreciation->excel($tahun), "penyusutan-aset-{$tahun}.xlsx")
            ->deleteFileAfterSend();
    }
}
