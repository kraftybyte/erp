{{-- Uang masuk & keluar (keluar dari nota advance & expense). $report = AnalyticsDashboard::getSpendingReport(). --}}
@php
    $short = fn ($amount) => \App\Helpers\Money::short($amount);
    $canExpense = \App\Filament\Resources\ExpenseResource::canViewAny();
    $canAdvance = \App\Filament\Resources\AdvanceResource::canViewAny();
@endphp

<style>
    .analytics-page .sr-stack { display: flex; flex-direction: column; gap: 1rem; margin-bottom: 1rem; }
    .analytics-page .sr-summary p { margin: 0 0 .5rem; font-size: .9rem; line-height: 1.6; color: var(--an-soft); }
    .analytics-page .sr-summary p:first-child { font-size: 1.05rem; font-weight: 600; color: var(--an-strong); }
    .analytics-page .sr-help { margin-top: .75rem; padding-top: .75rem; border-top: 1px solid rgb(var(--gray-200)); font-size: .8rem; line-height: 1.5; color: var(--an-muted); }
    .dark .analytics-page .sr-help { border-color: rgba(255, 255, 255, .1); }
    .analytics-page .sr-help a { color: rgb(var(--primary-600)); font-weight: 600; }
    .dark .analytics-page .sr-help a { color: rgb(var(--primary-400)); }

    .analytics-page .sr-kpi { display: flex; flex-direction: column; gap: .3rem; }
    .analytics-page .sr-kpi-label { font-size: .8rem; font-weight: 600; color: var(--an-soft); }
    .analytics-page .sr-kpi-value { font-size: clamp(1.1rem, 1.6vw, 1.4rem); font-weight: 700; line-height: 1.25; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; color: var(--an-strong); }
    .analytics-page .sr-kpi-note { font-size: .75rem; line-height: 1.4; color: var(--an-muted); }
    .analytics-page .sr-tone-success { color: rgb(var(--success-600)); }
    .dark .analytics-page .sr-tone-success { color: rgb(var(--success-400)); }
    .analytics-page .sr-tone-warning { color: rgb(var(--warning-600)); }
    .analytics-page .sr-tone-info { color: rgb(var(--info-600)); }
    .analytics-page .sr-tone-danger { color: rgb(var(--danger-600)); }
    .dark .analytics-page .sr-tone-warning { color: rgb(var(--warning-400)); }
    .dark .analytics-page .sr-tone-info { color: rgb(var(--info-400)); }
    .dark .analytics-page .sr-tone-danger { color: rgb(var(--danger-400)); }

    .analytics-page .sr-bars { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: .75rem; }
    .analytics-page .sr-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .3rem .75rem; align-items: baseline; }
    .analytics-page .sr-row-label { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .85rem; color: var(--an-strong); }
    .analytics-page .sr-row-sub { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .75rem; color: var(--an-muted); }
    .analytics-page .sr-row-value { white-space: nowrap; font-size: .85rem; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--an-strong); }
    .analytics-page .sr-row-value small { margin-left: .3rem; font-size: .75rem; font-weight: 400; color: var(--an-muted); }
    .analytics-page .sr-bar { grid-column: 1 / -1; display: flex; height: .5rem; border-radius: 4px; overflow: hidden; background: rgb(var(--gray-100)); }
    .dark .analytics-page .sr-bar { background: rgba(255, 255, 255, .08); }
    .analytics-page .sr-bar > span { display: block; height: 100%; background: rgb(var(--primary-500)); }
    .analytics-page .sr-bar > .sr-advance { background: rgb(var(--info-500)); }
    .analytics-page .sr-bar > .sr-over { background: rgb(var(--danger-500)); }
    .analytics-page .sr-bar > .sr-in, .analytics-page .sr-legend i.sr-in { background: rgb(var(--success-500)); }
    .analytics-page .sr-legend { display: flex; flex-wrap: wrap; gap: .3rem 1rem; margin: 0 0 1rem; font-size: .75rem; color: var(--an-muted); }
    .analytics-page .sr-legend i { display: inline-block; width: .6rem; height: .6rem; margin-right: .35rem; border-radius: 2px; vertical-align: -1px; background: rgb(var(--primary-500)); }
    .analytics-page .sr-legend i.sr-advance { background: rgb(var(--info-500)); }
    .analytics-page .sr-empty { margin: 0; font-size: .85rem; color: var(--an-muted); }
    .analytics-page .sr-open a { color: inherit; text-decoration: none; }
    .analytics-page .sr-open a:hover .sr-row-label { text-decoration: underline; }
    .analytics-page .sr-over-text { color: rgb(var(--danger-600)); }
    .dark .analytics-page .sr-over-text { color: rgb(var(--danger-400)); }
    .analytics-page .sr-picker { display: flex; flex-direction: column; gap: .4rem; max-width: 40rem; }
    .analytics-page .sr-link { color: rgb(var(--primary-600)); font-size: .85rem; font-weight: 600; }
    .dark .analytics-page .sr-link { color: rgb(var(--primary-400)); }
    .analytics-page .sr-cell-sub { display: block; font-size: .75rem; color: var(--an-muted); }
</style>

<div class="sr-stack">
    {{-- Pilih satu advance; kosong = laporan semua advance & expense --}}
    <div class="card">
        <div class="card-body sr-picker">
            <label for="sr-advance-pick" class="sr-kpi-label">Lihat satu advance</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="sr-advance-pick" wire:model.live="advanceId">
                    <option value="">Semua advance & expense</option>
                    @foreach($advanceOptions as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
    </div>

    @if($advanceReport)
        @include('filament.pages.partials.advance-report')
    @else
    {{-- Ringkasan dalam kalimat --}}
    <div class="card">
        <div class="card-header">
            <h3><x-heroicon-o-document-text class="stat-icon" /> Ringkasan {{ $report['period'] }}</h3>
        </div>
        <div class="card-body sr-summary">
            @foreach($report['summary'] as $line)
                <p>{{ $line }}</p>
            @endforeach

            @if($canExpense || $canAdvance)
                <div class="sr-help">
                    @if($canExpense)<a href="{{ \App\Filament\Resources\ExpenseResource::getUrl('index') }}">Buka daftar expense</a>@endif
                    @if($canExpense && $canAdvance) · @endif
                    @if($canAdvance)<a href="{{ \App\Filament\Resources\AdvanceResource::getUrl('index') }}">Buka daftar advance</a>@endif
                </div>
            @endif
        </div>
    </div>

    {{-- Angka utama --}}
    <div class="top-stats-grid" style="margin-bottom:0;">
        @foreach($report['cards'] as $card)
            <div class="card stat-mini">
                <div class="sr-kpi">
                    <span class="sr-kpi-label">{{ $card['label'] }}</span>
                    <span class="sr-kpi-value sr-tone-{{ $card['tone'] }}">{{ empty($card['signed']) ? \App\Helpers\Money::rupiah($card['value']) : \App\Helpers\Money::signed($card['value']) }}</span>
                    <span class="sr-kpi-note">{{ $card['note'] }}</span>
                    @if(! empty($card['change']))
                        <span class="sr-kpi-note">
                            {{ $card['change']['percent'] > 0 ? 'Naik ' . $card['change']['percent'] . '%' : ($card['change']['percent'] < 0 ? 'Turun ' . abs($card['change']['percent']) . '%' : 'Sama') }}
                            dari {{ $card['change']['label'] }}
                        </span>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    <div class="grid-2">
        {{-- Tren --}}
        <div class="card">
            <div class="card-header"><h3><x-heroicon-o-calendar class="stat-icon" /> Uang masuk & keluar per bulan</h3></div>
            <div class="card-body">
                <div class="sr-legend"><span><i class="sr-in"></i>Masuk</span><span><i></i>Keluar: expense</span><span><i class="sr-advance"></i>Keluar: advance</span></div>
                <ul class="sr-bars">
                    @foreach($report['trend'] as $month)
                        <li class="sr-row">
                            <span class="sr-row-label">{{ $month['label'] }}</span>
                            <span class="sr-row-value">
                                {{ $month['in'] > 0 ? $short($month['in']) : '–' }} <small>masuk</small>
                                · {{ $month['total'] > 0 ? $short($month['total']) : '–' }} <small>keluar</small>
                            </span>
                            <span class="sr-bar" role="img" aria-label="Masuk {{ $short($month['in']) }}">
                                <span class="sr-in" style="width: {{ round($month['in'] / $report['trend_max'] * 100, 1) }}%"></span>
                            </span>
                            <span class="sr-bar" role="img" aria-label="Keluar: expense {{ $short($month['expense']) }}, advance {{ $short($month['advance']) }}">
                                <span style="width: {{ round($month['expense'] / $report['trend_max'] * 100, 1) }}%"></span>
                                <span class="sr-advance" style="width: {{ round($month['advance'] / $report['trend_max'] * 100, 1) }}%"></span>
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>

        {{-- Kategori --}}
        <div class="card">
            <div class="card-header"><h3><x-heroicon-o-tag class="stat-icon" /> Dipakai untuk apa</h3></div>
            <div class="card-body">
                @include('filament.pages.partials.spending-bars', ['rows' => $report['categories']])
            </div>
        </div>

        {{-- Project --}}
        <div class="card">
            <div class="card-header"><h3><x-heroicon-o-folder class="stat-icon" /> Per project</h3></div>
            <div class="card-body">
                @include('filament.pages.partials.spending-bars', ['rows' => $report['projects']])
            </div>
        </div>

        {{-- Orang --}}
        <div class="card">
            <div class="card-header"><h3><x-heroicon-o-user-group class="stat-icon" /> Per orang</h3></div>
            <div class="card-body">
                @include('filament.pages.partials.spending-bars', ['rows' => $report['people']])
            </div>
        </div>

        {{-- Uang muka belum dilaporkan --}}
        <div class="card">
            <div class="card-header">
                <h3><x-heroicon-o-exclamation-triangle class="stat-icon" /> Uang muka yang belum beres</h3>
                @if($report['open_count'] > count($report['open']))
                    <span class="badge-count">{{ count($report['open']) }} dari {{ $report['open_count'] }}</span>
                @endif
            </div>
            <div class="card-body">
                @if(count($report['open']))
                    <ul class="sr-bars sr-open">
                        @foreach($report['open'] as $row)
                            @php
                                $advance = $row['advance'];
                                $base    = max($row['disbursed'], $row['realized'], 1);
                                $paidAt  = $advance->paid_at ?? $advance->updated_at;
                            @endphp
                            <li>
                                @if($canAdvance)<a class="sr-row" href="{{ \App\Filament\Resources\AdvanceResource::getUrl('realisasi', ['record' => $advance]) }}">@else<div class="sr-row">@endif
                                    <span class="sr-row-label">
                                        {{ $advance->user?->fullName ?? 'Tanpa nama' }}
                                        <span class="sr-row-sub">{{ \App\Helpers\ClientLabel::project($advance->project) }}</span>
                                    </span>
                                    <span class="sr-row-value">
                                        @if($row['overrun'] > 0)
                                            <span class="sr-over-text">Lebih {{ $short($row['overrun']) }}</span>
                                        @else
                                            {{ $short($row['outstanding']) }} <small>belum dilaporkan</small>
                                        @endif
                                    </span>
                                    <span class="sr-bar" role="img" aria-label="Dilaporkan {{ $short($row['realized']) }} dari {{ $short($row['disbursed']) }}">
                                        <span style="width: {{ round(min($row['realized'], $row['disbursed']) / $base * 100, 1) }}%"></span>
                                        @if($row['overrun'] > 0)
                                            <span class="sr-over" style="width: {{ round($row['overrun'] / $base * 100, 1) }}%"></span>
                                        @endif
                                    </span>
                                    <span class="sr-row-sub" style="grid-column: 1 / -1;">
                                        Dilaporkan {{ $short($row['realized']) }} dari {{ $short($row['disbursed']) }}
                                        @if($paidAt) · dicairkan {{ \Carbon\Carbon::parse($paidAt)->locale('id')->diffForHumans() }} @endif
                                    </span>
                                @if($canAdvance)</a>@else</div>@endif
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="sr-empty">Semua uang muka yang sudah dicairkan sudah dilaporkan pemakaiannya.</p>
                @endif
            </div>
        </div>

        {{-- Barang/jasa --}}
        <div class="card">
            <div class="card-header"><h3><x-heroicon-o-shopping-cart class="stat-icon" /> Paling banyak dibeli</h3></div>
            <div class="card-body">
                @if(count($report['items']))
                    <ul class="sr-bars">
                        @foreach($report['items'] as $item)
                            <li class="sr-row">
                                <span class="sr-row-label" title="{{ $item['label'] }}">{{ $item['label'] }}</span>
                                <span class="sr-row-value">{{ $short($item['amount']) }} <small>{{ $item['count'] }}×</small></span>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="sr-empty">Belum ada item yang tercatat di periode ini.</p>
                @endif
            </div>
        </div>
    </div>
    @endif
</div>
