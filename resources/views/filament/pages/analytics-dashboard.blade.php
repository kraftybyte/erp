<x-filament-panels::page>
@php
try {
    $settings = app(\App\Settings\GeneralSettings::class);
} catch (\Exception $e) {
    $settings = null;
}

/*
|--------------------------------------------------------------------------
| Helper
|--------------------------------------------------------------------------
| Menghapus karakter # dari HEX color.
*/
$stripHash = fn ($value) => ltrim((string) ($value ?? ''), '#');

/*
|--------------------------------------------------------------------------
| Theme from GeneralSettings
|--------------------------------------------------------------------------
| site_theme disimpan dalam bentuk JSON / array.
*/
$themeArray = is_array($settings?->site_theme)
    ? $settings->site_theme
    : [];

/*
|--------------------------------------------------------------------------
| Default Theme Colors
|--------------------------------------------------------------------------
*/
$themeDefaults = [
    'primary'      => '90c646',
    'primary_dark' => '6fa335',
    'success'      => '10b981',
    'warning'      => 'f59e0b',
    'danger'       => 'ef4444',
    'info'         => '3b82f6',
];

/*
|--------------------------------------------------------------------------
| Merge Theme
|--------------------------------------------------------------------------
| Default → site_theme
| site_theme akan override default.
*/
$theme = array_merge(
    $themeDefaults,
    $themeArray
);

/*
|--------------------------------------------------------------------------
| Normalize HEX colors
|--------------------------------------------------------------------------
*/
$theme = array_map(
    $stripHash,
    $theme
);

/*
|--------------------------------------------------------------------------
| Primary Colors
|--------------------------------------------------------------------------
| Priority:
| 1. GeneralSettings field
| 2. site_theme
| 3. default
|--------------------------------------------------------------------------
*/

$primaryFrom = $stripHash(
    $settings?->primary_gradient_from
);

$primaryTo = $stripHash(
    $settings?->primary_gradient_to
);

$primaryColor = '#' . (
    $primaryFrom !== ''
        ? $primaryFrom
        : $theme['primary']
);

$secondaryColor = '#' . (
    $primaryTo !== ''
        ? $primaryTo
        : $theme['primary_dark']
);

/*
|--------------------------------------------------------------------------
| Semantic Colors
|--------------------------------------------------------------------------
*/

$successColor = '#' . (
    $theme['success'] ?: $themeDefaults['success']
);

$warningColor = '#' . (
    $theme['warning'] ?: $themeDefaults['warning']
);

$dangerColor = '#' . (
    $theme['danger'] ?: $themeDefaults['danger']
);

$infoColor = '#' . (
    $theme['info'] ?: $themeDefaults['info']
);

/*
|--------------------------------------------------------------------------
| HEX → RGBA Helper
|--------------------------------------------------------------------------
|
| Example:
| $rgba('#90c646', 0.1)
| → rgba(144, 198, 70, 0.1)
|
*/
$rgba = function ($hex, $opacity) {
    $hex = ltrim(
        (string) ($hex ?? '#000000'),
        '#'
    );

    if (strlen($hex) === 3) {
        $hex =
            $hex[0] . $hex[0] .
            $hex[1] . $hex[1] .
            $hex[2] . $hex[2];
    }

    if (strlen($hex) !== 6) {
        $hex = '000000';
    }

    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));

    return "rgba({$r}, {$g}, {$b}, {$opacity})";
};
@endphp

    <style>
 :root {
        --primary: {{ $primaryColor }};
        --primary-dark: {{ $secondaryColor }};

        --success: {{ $successColor }};
        --warning: {{ $warningColor }};
        --danger: {{ $dangerColor }};
        --info: {{ $infoColor }};

        --primary-05: {{ $rgba($primaryColor, 0.05) }};
        --primary-10: {{ $rgba($primaryColor, 0.10) }};
        --primary-15: {{ $rgba($primaryColor, 0.15) }};
        --primary-20: {{ $rgba($primaryColor, 0.20) }};
        --primary-30: {{ $rgba($primaryColor, 0.30) }};
    }
        .analytics-page {
            width: 100%;
            max-width: 100%;
            margin: 0;
            padding: 1.25rem;
            box-sizing: border-box;
            overflow: hidden;
        }

        /* =========================================================
           FILTER BAR
        ========================================================= */

        .filter-bar {
            width: 100%;
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 1rem;
            margin-bottom: 1.5rem;
            padding: 1rem;
            background: #f9fafb;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            box-sizing: border-box;
        }

        .filter-group {
            justify-content: center;
            display: flex;
            flex-direction: column;
            gap: .4rem;
            min-width: 0;
        }

        .filter-label {
            font-size: .7rem;
            font-weight: 600;
            color: #6b7280;
        }

        .filter-input {
            width: 160px;
            max-width: 100%;
            height: 40px;
            padding: 0 .75rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background: #fff;
            color: #374151;
            font-size: .8rem;
            box-sizing: border-box;
        }

        .quick-filters {
            display: flex;
            flex-wrap: wrap;
            gap: .4rem;
            justify-content: flex-start;
        }

        .quick-btn {
            height: 40px;
            padding: 0 .8rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background: #fff;
            color: #4b5563;
            font-size: .75rem;
            cursor: pointer;
            white-space: nowrap;
            transition: all .15s ease;
        }

        .quick-btn:hover {
            background: #f3f4f6;
        }

        .quick-btn.active {
            background: var(--primary, #90c646);
            border-color: var(--primary, #90c646);
            color: #fff;
        }

        /* =========================================================
           TABS
        ========================================================= */

        .tab-container {
            width: 100%;
            display: flex;
            flex-wrap: wrap;
            gap: .3rem;
            margin-bottom: 1.5rem;
            justify-content: center;
            box-sizing: border-box;
        }

        .tab-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: .4rem;
            min-height: 38px;
            padding: .55rem .85rem;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            background: #fff;
            color: #6b7280;
            font-size: .75rem;
            font-weight: 600;
            cursor: pointer;
            white-space: nowrap;
            transition: all .15s ease;
        }

        .tab-btn:hover {
            border-color: #d1d5db;
            color: #374151;
            background: #f9fafb;
        }

        .tab-btn.active {
            background: var(--primary, #90c646);
            border-color: var(--primary, #90c646);
            color: #fff;
        }

        .tab-icon {
            width: 1rem;
            height: 1rem;
            flex-shrink: 0;
        }

        .stat-icon {
            width: .95rem;
            height: .95rem;
            flex-shrink: 0;
            vertical-align: -2px;
            display: inline-block;
        }

        .section-icon {
            width: .95rem;
            height: .95rem;
            flex-shrink: 0;
        }

        .badge-icon {
            width: .8rem;
            height: .8rem;
            flex-shrink: 0;
            display: inline-block;
            vertical-align: -1px;
        }

        /* =========================================================
           GRID SYSTEM
        ========================================================= */

        .top-stats-grid {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
            box-sizing: border-box;
        }

        .top-stats-grid.three-stats {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }

        .top-stats-grid.projects-stats {
            max-width: 900px;
            margin-left: auto;
            margin-right: auto;
        }

        .grid-2 {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1rem;
            box-sizing: border-box;
        }

        .grid-3 {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 1rem;
            box-sizing: border-box;
        }

        .overview-grid {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
            box-sizing: border-box;
        }

        .overview-col {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }

        /* =========================================================
           CARD
        ========================================================= */

        .card {
            min-width: 0;
            width: 100%;
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            box-shadow: 0 1px 2px rgba(0, 0, 0, .03);
            overflow: hidden;
            box-sizing: border-box;
        }

        .card:hover {
            box-shadow: 0 3px 10px rgba(0, 0, 0, .05);
        }

        .card-header {
            min-width: 0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: .75rem;
            padding: .9rem 1rem;
            background: #fafafa;
            border-bottom: 1px solid #f3f4f6;
            box-sizing: border-box;
        }

        .card-header h3 {
            min-width: 0;
            margin: 0;
            font-size: .8rem;
            font-weight: 600;
            color: #1f2937;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            display: flex;
            align-items: center;
            gap: .4rem;
        }

        .card-body {
            min-width: 0;
            padding: 1rem;
            box-sizing: border-box;
        }

        .card-body-title {
            display: flex;
            align-items: center;
            gap: .4rem;
            font-size: .875rem;
            font-weight: 600;
            margin: 0 0 .75rem;
            color: #1f2937;
        }

        /* =========================================================
           STAT CARDS
        ========================================================= */

        .stat-mini {
            padding: 1rem;
            min-width: 0;
        }

        .stat-mini-content {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: .4rem;
        }

        .stat-mini-label {
            font-size: .68rem;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: .35px;
            font-weight: 600;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            display: flex;
            align-items: center;
            gap: .3rem;
        }

        .stat-mini-value {
            min-width: 0;
            font-size: clamp(1rem, 1.5vw, 1.35rem);
            font-weight: 700;
            color: #1f2937;
            line-height: 1.3;
            overflow-wrap: anywhere;
        }

        .stat-value.text-success,
        .stat-mini-value.text-success {
            color: #10b981;
        }

        .stat-value.text-danger,
        .stat-mini-value.text-danger {
            color: #ef4444;
        }

        .stat-value.text-warning,
        .stat-mini-value.text-warning {
            color: #f59e0b;
        }

        .stat-value.text-primary,
        .stat-mini-value.text-primary {
            color: var(--primary, #90c646);
        }

        .stat-value.text-info,
        .stat-mini-value.text-info {
            color: #3b82f6;
        }

        /* =========================================================
           MINI STATS
        ========================================================= */

        .mini-stats {
            display: flex;
            flex-direction: column;
            gap: 0;
        }

        .mini-stat {
            min-width: 0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: .75rem 0;
            border-bottom: 1px solid #f3f4f6;
        }

        .mini-stat:last-child {
            border-bottom: none;
        }

        .mini-stat-label {
            min-width: 0;
            font-size: .8rem;
            color: #6b7280;
            overflow: hidden;
            text-overflow: ellipsis;
            display: flex;
            align-items: center;
            gap: .35rem;
        }

        .mini-stat-value {
            flex-shrink: 0;
            font-size: .85rem;
            font-weight: 600;
            color: #1f2937;
            text-align: right;
        }

        /* =========================================================
           ACCOUNT
        ========================================================= */

        .account-list {
            display: flex;
            flex-direction: column;
            gap: .5rem;
        }

        .account-row {
            min-width: 0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: .8rem;
            background: #f9fafb;
            border-radius: 8px;
            box-sizing: border-box;
        }

        .account-row > div:first-child {
            min-width: 0;
        }

        .account-row small {
            display: block;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .account-balance {
            font-size: .85rem;
            font-weight: 700;
            color: #1f2937;
            white-space: nowrap;
        }

        .text-right {
            text-align: right;
        }

        .text-gray-500 {
            color: #6b7280;
        }

        .text-sm {
            font-size: .8rem;
        }

        /* =========================================================
           TABLE
        ========================================================= */

        .table-wrapper {
            width: 100%;
            max-width: 100%;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
        }

        .data-table {
            width: 100%;
            min-width: 650px;
            border-collapse: collapse;
            font-size: .78rem;
        }

        .data-table th {
            padding: .75rem .85rem;
            text-align: left;
            font-size: .65rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: .35px;
            color: #6b7280;
            background: #f9fafb;
            border-bottom: 1px solid #e5e7eb;
            white-space: nowrap;
        }

        .data-table td {
            padding: .75rem .85rem;
            border-bottom: 1px solid #f3f4f6;
            color: #374151;
            vertical-align: middle;
            white-space: nowrap;
        }

        .data-table tbody tr:hover td {
            background: #fafafa;
        }

        .data-table tr:last-child td {
            border-bottom: none;
        }

        /* =========================================================
           BADGES
        ========================================================= */

        .badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: .2rem;
            padding: .25rem .55rem;
            border-radius: 999px;
            font-size: .62rem;
            font-weight: 600;
            white-space: nowrap;
        }

        .badge-success {
            background: #dcfce7;
            color: #166534;
        }

        .badge-warning {
            background: #fef3c7;
            color: #92400e;
        }

        .badge-danger {
            background: #fee2e2;
            color: #991b1b;
        }

        .badge-info {
            background: #dbeafe;
            color: #1e40af;
        }

        .badge-gray {
            background: #f3f4f6;
            color: #475569;
        }

        .badge-purple {
            background: #ede9fe;
            color: #5b21b6;
        }

        .badge-cyan {
            background: #cffafe;
            color: #0e7490;
        }

        .badge-count {
            flex-shrink: 0;
            padding: .25rem .5rem;
            border-radius: 999px;
            background: #e5e7eb;
            color: #6b7280;
            font-size: .62rem;
            font-weight: 600;
            white-space: nowrap;
        }

        /* =========================================================
           SECTION
        ========================================================= */

        .section {
            min-width: 0;
            margin-bottom: 1.5rem;
        }

        .section:last-child {
            margin-bottom: 0;
        }

        .section-title {
            display: flex;
            align-items: center;
            gap: .5rem;
            margin: 0 0 .75rem;
            font-size: .85rem;
            font-weight: 600;
            color: #1f2937;
        }

        .section-title::after {
            content: "";
            flex: 1;
            height: 1px;
            background: #e5e7eb;
        }

        /* =========================================================
           EMPTY STATE
        ========================================================= */

        .empty-state {
            padding: 2rem 1rem;
            text-align: center;
        }

        .empty-state-icon {
            margin-bottom: .5rem;
            font-size: 2rem;
            opacity: .35;
        }

        .empty-state-text {
            font-size: .8rem;
            color: #9ca3af;
        }

        /* =========================================================
           PAGINATION
        ========================================================= */

        .pagination {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: .35rem;
        }

        .pagination-btn {
            min-width: 34px;
            height: 34px;
            padding: 0 .6rem;
            border: 1px solid #d1d5db;
            border-radius: 7px;
            background: #fff;
            color: #4b5563;
            font-size: .75rem;
            cursor: pointer;
        }

        .pagination-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 34px;
            height: 34px;
            padding: 0 .6rem;
            border: 1px solid #d1d5db;
            border-radius: 7px;
            background: #fff;
            color: #4b5563;
            font-size: .75rem;
            cursor: pointer;
            transition: all .15s ease;
            box-sizing: border-box;
            line-height: 1;
        }

        .pagination-btn:hover:not(.disabled):not(.active) {
            background: var(--primary-10, #f3f4f6);
            border-color: var(--primary, #90c646);
            color: var(--primary, #90c646);
        }

        .pagination-btn.active {
            background: var(--primary, #90c646);
            color: #fff;
            border-color: var(--primary, #90c646);
        }

        .pagination-btn.disabled {
            opacity: .45;
            cursor: not-allowed;
        }

        /* =========================================================
           STATUS DOT
        ========================================================= */

        .status-dot {
            display: inline-block;
            width: 7px;
            height: 7px;
            margin-right: .35rem;
            border-radius: 50%;
        }

        .status-dot.success {
            background: #10b981;
        }

        .status-dot.warning {
            background: #f59e0b;
        }

        .status-dot.danger {
            background: #ef4444;
        }

        .status-dot.info {
            background: #3b82f6;
        }

        .status-dot.gray {
            background: #6b7280;
        }

        /* =========================================================
           HELPERS
        ========================================================= */

        .stack-gap,
        .card-gap {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }

        .mt-section {
            margin-top: 1.5rem;
        }

        .mb-section {
            margin-bottom: 1.5rem;
        }

        /* =========================================================
           FILAMENT COMPATIBILITY
        ========================================================= */

        .fi-page,
        .fi-page-content,
        .fi-main {
            min-width: 0;
        }

        /* =========================================================
           LARGE TABLET / SMALL DESKTOP
        ========================================================= */

        @media (max-width: 1280px) {

            .analytics-page {
                padding: 1rem;
            }

            .top-stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .top-stats-grid.three-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .overview-grid,
            .grid-2 {
                grid-template-columns: minmax(0, 1fr);
            }

            .grid-3 {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .filter-bar {
                align-items: stretch;
            }

            .filter-group {
                flex: 1 1 auto;
            }

            .filter-input {
                width: 100%;
            }
        }

        /* =========================================================
           MOBILE
        ========================================================= */

        @media (max-width: 640px) {

            .analytics-page {
                padding: .75rem;
            }

            .top-stats-grid,
            .top-stats-grid.three-stats,
            .top-stats-grid.projects-stats,
            .grid-2,
            .grid-3,
            .overview-grid {
                grid-template-columns: minmax(0, 1fr) !important;
            }

            .filter-bar {
                flex-direction: column;
                gap: .75rem;
                padding: .75rem;
            }

            .filter-group {
                width: 100%;
            }

            .quick-filters {
                width: 100%;
            }

            .quick-btn {
                flex: 1 1 auto;
            }

            .tab-container {
                flex-wrap: nowrap !important;
                overflow-x: auto;
                padding-bottom: .35rem;
                scrollbar-width: thin;
            }

            .tab-btn {
                flex-shrink: 0;
            }

            .card-body {
                padding: .85rem;
            }

            .stat-mini {
                padding: .85rem;
            }

            .account-row {
                align-items: flex-start;
                flex-direction: column;
            }

            .account-row .text-right {
                width: 100%;
                text-align: left;
            }

            .data-table {
                min-width: 600px;
            }

            .mini-stat {
                align-items: flex-start;
            }
        }

        /* =========================================================
           DARK MODE
        ========================================================= */

        .dark .analytics-page .card {
            background: #18181b;
            border-color: #27272a;
        }

        .dark .analytics-page .card-header,
        .dark .analytics-page .filter-bar {
            background: #18181b;
            border-color: #27272a;
        }

        .dark .analytics-page .tab-btn,
        .dark .analytics-page .quick-btn,
        .dark .analytics-page .filter-input,
        .dark .analytics-page .pagination-btn {
            background: #18181b;
            border-color: #3f3f46;
            color: #d4d4d8;
        }

        .dark .analytics-page .data-table th {
            background: #27272a;
            color: #a1a1aa;
        }

        .dark .analytics-page .data-table td {
            border-color: #27272a;
            color: #d4d4d8;
        }

        .dark .analytics-page .mini-stat {
            border-color: #27272a;
        }

        .dark .analytics-page .mini-stat-label,
        .dark .analytics-page .stat-mini-label,
        .dark .analytics-page .filter-label {
            color: #a1a1aa;
        }

        .dark .analytics-page .mini-stat-value,
        .dark .analytics-page .stat-mini-value,
        .dark .analytics-page .card-header h3,
        .dark .analytics-page .section-title {
            color: #f4f4f5;
        }

        .dark .analytics-page .account-row {
            background: #27272a;
        }

        /* =========================================================
           KONTRAS & MODE GELAP (lanjutan)
           Angka berwarna memakai shade 600 tema (minimal 4,5:1; dulu hijau
           2,5:1 dan oranye 2,1:1), shade 400 di mode gelap. Warna netral
           inline memakai --an-* supaya ikut mode gelap.
        ========================================================= */

        .analytics-page { --an-muted: rgb(var(--gray-500)); --an-strong: rgb(var(--gray-950)); --an-soft: rgb(var(--gray-600)); --an-surface: rgba(var(--gray-950), .03); }
        .dark .analytics-page { --an-muted: rgb(var(--gray-300)); --an-strong: #fff; --an-soft: rgb(var(--gray-300)); --an-surface: rgba(255, 255, 255, .05); }

        .analytics-page .text-success { color: rgb(var(--success-600)); }
        .analytics-page .text-danger  { color: rgb(var(--danger-600)); }
        .analytics-page .text-warning { color: rgb(var(--warning-600)); }
        .analytics-page .text-info    { color: rgb(var(--info-600)); }
        .dark .analytics-page .text-success { color: rgb(var(--success-400)); }
        .dark .analytics-page .text-danger  { color: rgb(var(--danger-400)); }
        .dark .analytics-page .text-warning { color: rgb(var(--warning-400)); }
        .dark .analytics-page .text-info    { color: rgb(var(--info-400)); }

        .dark .analytics-page .card-body-title,
        .dark .analytics-page .account-balance,
        .dark .analytics-page .account-row strong { color: #fff; }
        .dark .analytics-page .account-row small,
        .dark .analytics-page .text-gray-500,
        .dark .analytics-page .empty-state-text,
        .dark .analytics-page .badge-count { color: rgb(var(--gray-300)); }
        .dark .analytics-page .badge-count { background: rgba(255, 255, 255, .08); }
        .dark .analytics-page .data-table tbody tr:hover td { background: rgba(255, 255, 255, .03); }
        .dark .analytics-page .quick-btn:hover,
        .dark .analytics-page .tab-btn:hover { background: rgba(255, 255, 255, .06); color: #fff; }
        .dark .analytics-page .section-title::after { background: rgba(255, 255, 255, .1); }
        .analytics-page .badge-count { color: rgb(var(--gray-600)); }
        .analytics-page .empty-state-text { color: var(--an-muted); }
    </style>


    <div class="analytics-page">

        {{-- =====================================================
            FILTER BAR
        ====================================================== --}}

        <div class="filter-bar">

            <div class="filter-group">

                <span class="filter-label">
                    Periode
                </span>

                <div class="quick-filters">

                    <button
                        type="button"
                        wire:click="setDateRange('today')"
                        class="quick-btn {{ $dateRange === 'today' ? 'active' : '' }}"
                    >
                        Hari ini
                    </button>

                    <button
                        type="button"
                        wire:click="setDateRange('this_week')"
                        class="quick-btn {{ $dateRange === 'this_week' ? 'active' : '' }}"
                    >
                        Minggu ini
                    </button>

                    <button
                        type="button"
                        wire:click="setDateRange('this_month')"
                        class="quick-btn {{ $dateRange === 'this_month' ? 'active' : '' }}"
                    >
                        Bulan ini
                    </button>

                    <button
                        type="button"
                        wire:click="setDateRange('last_month')"
                        class="quick-btn {{ $dateRange === 'last_month' ? 'active' : '' }}"
                    >
                        Bulan lalu
                    </button>

                    <button
                        type="button"
                        wire:click="setDateRange('this_quarter')"
                        class="quick-btn {{ $dateRange === 'this_quarter' ? 'active' : '' }}"
                    >
                        Kuartal ini
                    </button>

                    <button
                        type="button"
                        wire:click="setDateRange('this_year')"
                        class="quick-btn {{ $dateRange === 'this_year' ? 'active' : '' }}"
                    >
                        Tahun ini
                    </button>

                </div>

            </div>


            <div class="filter-group">

                <span class="filter-label">
                    Dari
                </span>

                <input
                    type="date"
                    wire:model.live="dateFrom"
                    class="filter-input"
                >

            </div>


            <div class="filter-group">

                <span class="filter-label">
                    Sampai
                </span>

                <input
                    type="date"
                    wire:model.live="dateTo"
                    class="filter-input"
                >

            </div>

        </div>


        {{-- =====================================================
            TABS
        ====================================================== --}}

        <div class="tab-container">

            <button
                type="button"
                wire:click="$set('activeTab', 'overview')"
                class="tab-btn @if($activeTab === 'overview') active @endif"
            >
                <x-heroicon-o-chart-pie class="tab-icon" />
                Ringkasan
            </button>

            <button
                type="button"
                wire:click="$set('activeTab', 'revenue')"
                class="tab-btn @if($activeTab === 'revenue') active @endif"
            >
                <x-heroicon-o-banknotes class="tab-icon" />
                Pendapatan
            </button>

            <button
                type="button"
                wire:click="$set('activeTab', 'expenses')"
                class="tab-btn @if($activeTab === 'expenses') active @endif"
            >
                <x-heroicon-o-credit-card class="tab-icon" />
                Advance & Expense
            </button>

            <button
                type="button"
                wire:click="$set('activeTab', 'projection')"
                class="tab-btn @if($activeTab === 'projection') active @endif"
            >
                <x-heroicon-o-calendar-days class="tab-icon" />
                Proyeksi Advance
            </button>

            <button
                type="button"
                wire:click="$set('activeTab', 'transactions')"
                class="tab-btn @if($activeTab === 'transactions') active @endif"
            >
                <x-heroicon-o-building-library class="tab-icon" />
                Transaksi
            </button>

            <button
                type="button"
                wire:click="$set('activeTab', 'pipeline')"
                class="tab-btn @if($activeTab === 'pipeline') active @endif"
            >
                <x-heroicon-o-flag class="tab-icon" />
                Pipeline
            </button>

            <button
                type="button"
                wire:click="$set('activeTab', 'projects')"
                class="tab-btn @if($activeTab === 'projects') active @endif"
            >
                <x-heroicon-o-folder class="tab-icon" />
                Project
            </button>

            <button
                type="button"
                wire:click="$set('activeTab', 'assets')"
                class="tab-btn @if($activeTab === 'assets') active @endif"
            >
                <x-heroicon-o-building-office class="tab-icon" />
                Aset
            </button>

        </div>


        {{-- Tiap tab: angka mengikuti periode di atas, kecuali yang ditulis "sekarang" atau "semua". --}}
        @php $rp = fn ($value) => \App\Helpers\Money::signed($value); @endphp

        {{-- RINGKASAN --}}
        @if($activeTab === 'overview')
            @php
                $data = $this->getOverviewData();
                $net  = $data['money']['in'] - $data['money']['out'];
            @endphp

            @include('filament.pages.partials.analytics-cards', ['cards' => [
                ['icon' => 'arrow-down-left', 'label' => 'Uang masuk', 'value' => $rp($data['money']['in']), 'tone' => 'success', 'note' => $data['period']],
                ['icon' => 'arrow-up-right', 'label' => 'Uang keluar', 'value' => $rp($data['money']['out']), 'tone' => 'danger', 'note' => 'Dari nota, ' . $data['period']],
                ['icon' => 'scale', 'label' => 'Selisih', 'value' => $rp($net), 'tone' => $net < 0 ? 'danger' : 'success', 'note' => 'Masuk − keluar'],
                ['icon' => 'building-library', 'label' => 'Saldo rekening', 'value' => $rp($data['accounts']->sum('available_balance')), 'tone' => 'info', 'note' => 'Sekarang'],
            ]])

            <div class="overview-grid">
                <div class="overview-col">
                    @include('filament.pages.partials.analytics-list', ['title' => 'Rincian ' . $data['period'], 'icon' => 'arrow-trending-up', 'rows' => [
                        ['label' => 'Pembayaran klien', 'value' => $rp($data['revenue']['period']), 'tone' => 'success'],
                        ['label' => 'Uang masuk lainnya', 'value' => $rp($data['money']['in_other'])],
                        ['label' => 'Nota expense', 'value' => $rp($data['money']['expense']), 'tone' => 'danger'],
                        ['label' => 'Nota advance', 'value' => $rp($data['money']['advance']), 'tone' => 'danger'],
                    ]])

                    @include('filament.pages.partials.analytics-list', ['title' => 'Perlu ditindak sekarang', 'icon' => 'clock', 'rows' => [
                        ['label' => 'Expense menunggu persetujuan', 'value' => $data['expenses']['pending_count'], 'small' => $rp($data['expenses']['pending'])],
                        ['label' => 'Advance menunggu persetujuan', 'value' => $data['advances']['pending_count'], 'small' => $rp($data['advances']['pending'])],
                        ['label' => 'Nota di atas plafon', 'value' => $data['advances']['overrun_count'], 'small' => $rp($data['advances']['overrun'])],
                        ['label' => 'Pembayaran tanpa bukti', 'value' => $data['unproven']['count'], 'small' => $rp($data['unproven']['amount'])],
                        ['label' => 'Invoice belum dibayar', 'value' => $data['revenue']['pending_count'], 'small' => $rp($data['revenue']['pending'])],
                    ]])

                    @include('filament.pages.partials.analytics-list', ['title' => 'Sepanjang waktu', 'icon' => 'calendar', 'rows' => [
                        ['label' => 'Pendapatan diterima (semua)', 'value' => $rp($data['revenue']['all_time']), 'tone' => 'success'],
                        ['label' => 'Nota expense (semua)', 'value' => $rp($data['expenses']['all_time'])],
                        ['label' => 'Nota advance (semua)', 'value' => $rp($data['advances']['all_time'])],
                    ]])

                    @include('filament.pages.partials.analytics-list', ['title' => 'Leads & Deals', 'icon' => 'users', 'rows' => [
                        ['label' => 'Leads baru, ' . $data['period'], 'value' => $data['leads']['period']],
                        ['label' => 'Deal baru, ' . $data['period'], 'value' => $data['deals']['period']],
                        ['label' => 'Deal berjalan sekarang', 'value' => $data['deals']['active']],
                        ['label' => 'Leads jadi deal (semua)', 'value' => "{$data['leads']['converted']} dari {$data['leads']['total']}", 'small' => $data['leads']['conversion_rate'] . '%'],
                    ]])
                </div>

                <div class="overview-col">
                    <div class="card">
                        <div class="card-body">
                            <h3 class="card-body-title"><x-heroicon-o-building-library class="section-icon" /> Rekening, saldo sekarang</h3>
                            @include('filament.pages.partials.analytics-accounts', ['accounts' => $data['accounts']])
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <h3><x-heroicon-o-credit-card class="stat-icon" /> Advance diajukan, {{ $data['period'] }}</h3>
                            <span class="badge-count">{{ $data['advances']['recent']->count() }}</span>
                        </div>
                        <div class="table-wrapper">
                            <table class="data-table" style="min-width:0;">
                                <thead><tr><th>Tanggal</th><th>Nama</th><th style="text-align:right;">Nominal</th><th>Status</th></tr></thead>
                                <tbody>
                                    @forelse($data['advances']['recent'] as $advance)
                                        <tr>
                                            <td>{{ $advance->submission_date?->format('d/m/Y') ?? '-' }}</td>
                                            <td>{{ $advance->user?->name ?? '-' }}</td>
                                            <td style="text-align:right;">{{ $rp($advance->amount) }}</td>
                                            <td><span class="badge {{ match (true) { $advance->status === 'Selesai' => 'badge-success', $advance->status === 'Ditolak' => 'badge-danger', $advance->status === 'Pending' => 'badge-warning', default => 'badge-info' } }}">{{ $advance->status }}</span></td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4"><div class="empty-state"><div class="empty-state-text">Tidak ada advance diajukan di periode ini</div></div></td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        {{-- PENDAPATAN --}}
        @if($activeTab === 'revenue')
            @php
                $data  = $this->getRevenueData();
                $stats = $data['stats'];
                $label = ['paid' => 'Paid', 'partial' => 'Partial', 'pending' => 'Pending', 'draft' => 'Draft', 'cancelled' => 'Cancelled'];
                $badge = ['paid' => 'badge-success', 'partial' => 'badge-info', 'pending' => 'badge-warning', 'cancelled' => 'badge-danger'];
            @endphp

            @include('filament.pages.partials.analytics-cards', ['cards' => [
                ['icon' => 'banknotes', 'label' => 'Diterima', 'value' => $rp($stats->period_revenue), 'tone' => 'success', 'note' => 'Menurut tanggal bayar, ' . $data['period']],
                ['icon' => 'document-text', 'label' => 'Ditagih', 'value' => $rp($stats->billed['amount']), 'note' => $stats->billed['count'] . ' invoice bertanggal ' . $data['period']],
                ['icon' => 'clock', 'label' => 'Belum dibayar', 'value' => $rp($stats->pending_total), 'tone' => 'warning', 'note' => $stats->pending_count . ' invoice, sekarang'],
                ['icon' => 'exclamation-triangle', 'label' => 'Lewat jatuh tempo', 'value' => $rp($stats->overdue_total), 'tone' => 'danger', 'note' => $stats->overdue_count . ' invoice, sekarang'],
            ]])

            <div class="card-gap mb-section">
                <div class="overview-col">
                    <div class="card">
                        <div class="card-header"><h3><x-heroicon-o-banknotes class="stat-icon" /> Pembayaran diterima, {{ $data['period'] }}</h3></div>
                        <div class="table-wrapper">
                            <table class="data-table">
                                <thead><tr><th>Tanggal</th><th>Klien</th><th>Invoice</th><th>Rekening</th><th style="text-align:right;">Nominal</th></tr></thead>
                                <tbody>
                                    @forelse($data['payments'] as $payment)
                                        <tr>
                                            <td>{{ $payment->transaction_date?->format('d/m/Y') ?? '-' }}</td>
                                            <td>{{ $payment->invoice ? Str::limit(\App\Helpers\ClientLabel::invoice($payment->invoice), 30) : '-' }}</td>
                                            <td>{{ $payment->invoice?->uuid ?? '-' }}</td>
                                            <td>{{ $payment->paymentAccount?->name ?? '-' }}</td>
                                            <td style="text-align:right;" class="text-success">{{ $rp($payment->amount) }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5"><div class="empty-state"><div class="empty-state-text">Belum ada pembayaran di periode ini</div></div></td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="overview-col">
                    <div class="card">
                        <div class="card-header"><h3><x-heroicon-o-document-text class="stat-icon" /> Invoice bertanggal {{ $data['period'] }}</h3></div>
                        <div class="table-wrapper">
                            <table class="data-table">
                                <thead><tr><th>Invoice</th><th>Klien</th><th style="text-align:right;">Ditagih</th><th>Status</th><th>Jatuh tempo</th></tr></thead>
                                <tbody>
                                    @forelse($data['recent'] as $invoice)
                                        <tr>
                                            <td><strong>{{ $invoice->uuid }}</strong></td>
                                            <td>{{ Str::limit(\App\Helpers\ClientLabel::invoice($invoice), 30) }}</td>
                                            <td style="text-align:right;">{{ $rp($invoice->amountDue()) }}</td>
                                            <td><span class="badge {{ $badge[$invoice->status] ?? 'badge-gray' }}">{{ $label[$invoice->status] ?? 'Draft' }}</span></td>
                                            <td>{{ $invoice->due_date?->format('d/m/Y') ?? '-' }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5"><div class="empty-state"><div class="empty-state-text">Tidak ada invoice bertanggal di periode ini</div></div></td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            @include('filament.pages.partials.analytics-list', ['title' => 'Semua invoice menurut status', 'icon' => 'chart-pie', 'rows' => [
                ...collect($label)->map(fn ($text, $status) => ['label' => $text, 'value' => $data['distribution']->{"{$status}_count"}, 'small' => $rp($data['distribution']->{$status})])->values()->all(),
                ['label' => 'Proforma (belum jadi tagihan)', 'value' => $data['distribution']->proforma_count, 'small' => $rp($data['distribution']->proforma)],
                ['label' => 'Pendapatan diterima (semua)', 'value' => $rp($stats->total_revenue), 'tone' => 'success'],
            ]])
        @endif

        {{-- ADVANCE & EXPENSE --}}
        @if($activeTab === 'expenses')
            @php $advanceReport = $this->getAdvanceReport(); @endphp
            @include('filament.pages.partials.spending-report', [
                'advanceReport'  => $advanceReport,
                'advanceOptions' => $this->getAdvanceOptions(),
                'report'         => $advanceReport ? null : $this->getSpendingReport(),
            ])
        @endif

        {{-- PROYEKSI ADVANCE --}}
        @if($activeTab === 'projection')
            @include('filament.pages.partials.analytics-projection', ['data' => $this->getProjectionData()])
        @endif

        {{-- TRANSAKSI --}}
        @if($activeTab === 'transactions')
            @php $data = $this->getTransactionsData(); @endphp

            @include('filament.pages.partials.analytics-cards', ['cards' => [
                ['icon' => 'arrow-down-left', 'label' => 'Masuk rekening', 'value' => $rp($data['summary']['total_in']), 'tone' => 'success', 'note' => $data['period']],
                ['icon' => 'arrow-up-right', 'label' => 'Keluar rekening', 'value' => $rp($data['summary']['total_out']), 'tone' => 'danger', 'note' => $data['period']],
                ['icon' => 'scale', 'label' => 'Selisih', 'value' => $rp($data['summary']['net']), 'tone' => $data['summary']['net'] < 0 ? 'danger' : 'success', 'note' => 'Masuk − keluar'],
            ]])

            <p class="text-sm" style="color:var(--an-muted);margin:-.5rem 0 1rem;">
                Menurut tanggal transaksi di rekening, bukan tanggal nota, jadi bisa berbeda dengan Ringkasan. Pindah uang ke Kas Kecil tidak dihitung.
            </p>

            <div class="card-gap mb-section">
                <div class="overview-col">
                    <div class="card">
                        <div class="card-body">
                            <h3 class="card-body-title"><x-heroicon-o-building-library class="section-icon" /> Per rekening</h3>
                            @include('filament.pages.partials.analytics-accounts', ['accounts' => $data['accounts'], 'moves' => true])
                        </div>
                    </div>
                </div>

                <div class="overview-col">
                    <div class="card">
                        <div class="card-header">
                            <h3><x-heroicon-o-document-text class="stat-icon" /> Transaksi, {{ $data['period'] }}</h3>
                            <span class="badge-count">{{ $data['transactions']->total() }}</span>
                        </div>
                        <div class="table-wrapper">
                            <table class="data-table">
                                <thead><tr><th>Tanggal</th><th>Rekening</th><th>Jenis</th><th>Keterangan</th><th style="text-align:right;">Nominal</th></tr></thead>
                                <tbody>
                                    @forelse($data['transactions'] as $transaction)
                                        <tr>
                                            <td>{{ $transaction->transaction_date?->format('d/m/Y') ?? '-' }}</td>
                                            <td>{{ $transaction->paymentAccount?->name ?? '-' }}</td>
                                            <td>{{ $transaction->kind }}</td>
                                            <td title="{{ $transaction->description }}">{{ Str::limit($transaction->description ?: '-', 40) }}</td>
                                            <td style="text-align:right;" class="{{ $transaction->type === 'in' ? 'text-success' : 'text-danger' }}">{{ $transaction->type === 'in' ? '+' : '−' }} {{ $rp($transaction->amount) }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="5"><div class="empty-state"><div class="empty-state-text">Tidak ada transaksi di periode ini</div></div></td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                        @include('filament.pages.partials.analytics-pager', ['rows' => $data['transactions']])
                    </div>
                </div>
            </div>
        @endif

        {{-- PIPELINE --}}
        @if($activeTab === 'pipeline')
            @php $data = $this->getPipelineData(); @endphp

            @include('filament.pages.partials.analytics-cards', ['cards' => [
                ['icon' => 'flag', 'label' => 'Deal belum jadi', 'value' => $rp($data['open_value']), 'tone' => 'info', 'note' => $data['open_count'] . ' deal, sekarang'],
                ['icon' => 'document-text', 'label' => 'Quotation belum jadi invoice', 'value' => $rp($data['waiting']['value']), 'note' => $data['waiting']['count'] . ' quotation, sekarang'],
                ['icon' => 'clock', 'label' => 'Proforma belum dibayar', 'value' => $rp($data['proforma']['value']), 'tone' => 'warning', 'note' => $data['proforma']['count'] . ' proforma, sekarang'],
                ['icon' => 'user-plus', 'label' => 'Deal baru', 'value' => $data['new_deals'], 'tone' => 'success', 'note' => $data['period']],
            ]])

            <div class="overview-grid">
                <div class="overview-col">
                    @include('filament.pages.partials.analytics-list', ['title' => 'Semua deal menurut status', 'icon' => 'chart-pie', 'rows' => collect($data['stages'])
                        ->map(fn ($stage, $name) => ['label' => $name, 'value' => $stage['count'], 'small' => $rp($stage['value'])])->values()->all()])
                    @include('filament.pages.partials.analytics-list', ['title' => 'Uang diterima per klien, ' . $data['period'], 'icon' => 'users', 'empty' => 'Belum ada pembayaran klien di periode ini', 'rows' => [
                        ...$data['top_clients']->map(fn ($amount, $client) => ['label' => $client, 'value' => $rp($amount), 'tone' => 'success'])->values()->all(),
                        ...($data['paying'] ? [['label' => "Rata-rata dari {$data['paying']} klien yang membayar", 'value' => $rp($data['avg_client'])]] : []),
                    ]])
                </div>

                <div class="overview-col">
                    <div class="card">
                        <div class="card-header">
                            <h3><x-heroicon-o-document-text class="stat-icon" /> Quotation bertanggal {{ $data['period'] }}</h3>
                            <span class="badge-count">{{ $data['quotations']->count() }}</span>
                        </div>
                        <div class="table-wrapper">
                            <table class="data-table" style="min-width:0;">
                                <thead><tr><th>Tanggal</th><th>Klien</th><th style="text-align:right;">Total</th><th>Status</th></tr></thead>
                                <tbody>
                                    @forelse($data['quotations'] as $quotation)
                                        <tr>
                                            <td>{{ $quotation->date ? \Carbon\Carbon::parse($quotation->date)->format('d/m/Y') : '-' }}</td>
                                            <td>{{ Str::limit(\App\Helpers\ClientLabel::of($quotation->nama_pic, $quotation->nama_perusahaan), 40) }}</td>
                                            <td style="text-align:right;">{{ $rp($quotation->grand_total) }}</td>
                                            <td><span class="badge {{ ['Approved' => 'badge-success', 'Converted' => 'badge-info', 'Rejected' => 'badge-danger'][$quotation->status] ?? 'badge-warning' }}">{{ $quotation->status }}</span></td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4"><div class="empty-state"><div class="empty-state-text">Tidak ada quotation bertanggal di periode ini</div></div></td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        {{-- PROJECT --}}
        @if($activeTab === 'projects')
            @php $data = $this->getProjectsData(); @endphp

            @include('filament.pages.partials.analytics-cards', ['cards' => [
                ['icon' => 'folder', 'label' => 'Project', 'value' => $data['total'], 'tone' => 'info', 'note' => 'Berjalan di ' . $data['period']],
                ['icon' => 'arrow-path', 'label' => 'Belum selesai', 'value' => $data['active'], 'tone' => 'warning', 'note' => 'Tanpa yang di-hold'],
                ['icon' => 'exclamation-triangle', 'label' => 'Terlambat', 'value' => $data['late'], 'tone' => 'danger', 'note' => 'Lewat deadline, belum selesai'],
                ['icon' => 'check-circle', 'label' => 'Selesai', 'value' => $data['completed'], 'tone' => 'success', 'note' => $data['period']],
            ]])

            <div class="card mb-section">
                <div class="card-header">
                    <h3><x-heroicon-o-clipboard-document-list class="stat-icon" /> Daftar project</h3>
                    <span class="badge-count">{{ $data['by_status']->map(fn ($count, $status) => "{$status} {$count}")->implode(' · ') ?: '0' }}</span>
                </div>
                <div class="table-wrapper">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Project</th><th>Klien</th><th>Mulai</th><th>Deadline</th><th>Status</th>
                                @if($data['money'])<th style="text-align:right;">Uang masuk</th><th style="text-align:right;">Biaya</th><th style="text-align:right;">Laba</th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($data['all'] as $row)
                                <tr>
                                    <td><strong>{{ Str::limit($row['project']->nama_project, 35) }}</strong></td>
                                    <td>{{ Str::limit($row['project']->deal?->nama_perusahaan ?? ($row['project']->nama_perusahaan ?: '-'), 25) }}</td>
                                    <td>{{ $row['project']->timeline_mulai ? \Carbon\Carbon::parse($row['project']->timeline_mulai)->format('d/m/Y') : '-' }}</td>
                                    <td class="{{ $row['late'] ? 'text-danger' : '' }}">{{ $row['end'] ? \Carbon\Carbon::parse($row['end'])->format('d/m/Y') : '-' }}{{ $row['late'] ? ' (terlambat)' : '' }}</td>
                                    <td><span class="badge {{ $row['done'] ? 'badge-success' : ($row['status'] === 'Hold' ? 'badge-gray' : 'badge-info') }}">{{ $row['status'] }}</span></td>
                                    @if($data['money'])
                                        <td style="text-align:right;">{{ $row['money']['received'] === null ? '-' : $rp($row['money']['received']) }}</td>
                                        <td style="text-align:right;">{{ $rp($row['money']['cost']) }}</td>
                                        <td style="text-align:right;" class="{{ $row['money']['profit'] < 0 ? 'text-danger' : 'text-success' }}">{{ $row['money']['profit'] === null ? '-' : $rp($row['money']['profit']) }}</td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="8"><div class="empty-state"><div class="empty-state-text">Tidak ada project yang berjalan di periode ini</div></div></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @include('filament.pages.partials.analytics-pager', ['rows' => $data['all']])
            </div>
            @if($data['money'])
                <p class="text-sm" style="color:var(--an-muted);">Uang masuk, biaya, dan laba dihitung sejak project dimulai, sama dengan daftar Project. "-" berarti invoice klien dipakai beberapa project.</p>
            @endif
        @endif

        {{-- ASET --}}
        @if($activeTab === 'assets')
            @php $data = $this->getAssetsData(); @endphp

            @include('filament.pages.partials.analytics-cards', ['cards' => [
                ['icon' => 'building-office', 'label' => 'Aset dimiliki', 'value' => $data['total'], 'tone' => 'info', 'note' => 'Sekarang, tanpa yang sudah dilepas'],
                ['icon' => 'banknotes', 'label' => 'Harga beli', 'value' => $rp($data['total_value']), 'note' => 'Semua aset dimiliki'],
                ['icon' => 'calculator', 'label' => 'Nilai buku', 'value' => $rp($data['book']), 'tone' => 'success', 'note' => $data['without_group'] ? $data['without_group'] . ' aset belum punya kelompok harta' : 'Setelah penyusutan'],
                ['icon' => 'calendar', 'label' => 'Dibeli', 'value' => $rp($data['bought']['value']), 'note' => $data['bought']['count'] . ' aset, ' . $data['period']],
            ]])

            <div class="card mb-section">
                <div class="card-header">
                    <h3><x-heroicon-o-clipboard-document-list class="stat-icon" /> Daftar aset</h3>
                    <span class="badge-count">{{ $data['by_condition']->map(fn ($group, $condition) => "{$condition} {$group['count']}")->implode(' · ') ?: '0' }}</span>
                </div>
                <div class="table-wrapper">
                    <table class="data-table">
                        <thead><tr><th>Nama</th><th>Tanggal beli</th><th>Kondisi</th><th style="text-align:right;">Harga beli</th><th style="text-align:right;">Nilai buku</th><th>Penanggung jawab</th></tr></thead>
                        <tbody>
                            @forelse($data['all'] as $asset)
                                <tr>
                                    <td><strong>{{ $asset->nama_barang }}</strong></td>
                                    <td>{{ $asset->tanggal_pembelian?->format('d/m/Y') ?? '-' }}</td>
                                    <td><span class="badge {{ $asset->kondisi === 'Baru' ? 'badge-success' : 'badge-gray' }}">{{ $asset->kondisi ?: '-' }}</span></td>
                                    <td style="text-align:right;">{{ $rp($asset->harga_barang) }}</td>
                                    <td style="text-align:right;">{{ $rp($asset->state['book']) }}</td>
                                    <td>{{ $asset->user?->name ?? '-' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6"><div class="empty-state"><div class="empty-state-text">Belum ada aset</div></div></td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @include('filament.pages.partials.analytics-pager', ['rows' => $data['all']])
            </div>
        @endif

    </div>

</x-filament-panels::page>
