<?php

namespace App\Filament\Widgets;

use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\Widget;
use App\Models\FinancialAiReport;
use Illuminate\Support\Facades\Artisan;

class FinancialAnalyzer extends Widget
{
    use HasWidgetShield;

    protected static string $view = 'filament.widgets.financial-analyzer';

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';


    public ?FinancialAiReport $report = null;


    public function mount(): void
    {
        $this->report = FinancialAiReport::latest()->first();
    }

    public function generate(): void
    {
        Artisan::call('financial:analyze', ['--no-telegram' => true]);
        $this->report = FinancialAiReport::latest()->first();
    }

    protected function getViewData(): array
    {
        return [
            'report' => $this->report,
        ];
    }
}
