<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\AnnouncementWidget;
use App\Filament\Widgets\Calendar;
use App\Filament\Widgets\TaskTodayWidget;
use App\Filament\Widgets\TaskWidget;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    protected static ?string $navigationIcon = 'heroicon-o-home';
    protected static ?string $title = 'Dashboard';
    protected static ?int $navigationSort = -2;

    public function getColumns(): int|string|array
    {
        return [
            'default' => 1,
            'md'      => 2,
            'lg'      => 2,
            'xl'      => 2,
        ];
    }

    public function getHeaderWidgets(): array
    {
        // User sales (deal tertentu saja) tidak melihat pengumuman maupun agenda kantor.
        if (auth()->user()?->limitedDealIds() !== null) {
            return [];
        }

        return [
            AnnouncementWidget::class,
        ];
    }

    public function getFooterWidgets(): array
    {
        if (auth()->user()?->limitedDealIds() !== null) {
            return [];
        }

        return [
            Calendar::class,
        ];
    }

    public function getWidgets(): array
    {
        if (auth()->user()?->limitedDealIds() !== null) {
            return [];
        }

        return [
            TaskTodayWidget::class,
            TaskWidget::class,
        ];
    }
}
