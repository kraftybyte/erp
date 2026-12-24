{{-- Tab Advance & Expense. $report = AnalyticsDashboard::getSpendingReport() (null saat satu advance dipilih), $advanceReport = getAdvanceReport(). --}}
@php
    $short = fn ($amount) => \App\Helpers\Money::short($amount);
    $canExpense = \App\Filament\Resources\ExpenseResource::canViewAny();
    $canAdvance = \App\Filament\Resources\AdvanceResource::canViewAny();
@endphp

<style>
    .analytics-page .sr-stack { display: flex; flex-direction: column; gap: 1rem; margin-bottom: 1rem; }
    .analytics-page .sr-period { margin: 0; font-size: .85rem; font-weight: 600; color: var(--an-soft); }

    .analytics-page .sr-kpi { display: flex; flex-direction: column; gap: .3rem; }
    .analytics-page .sr-kpi-label { font-size: .85rem; font-weight: 600; color: var(--an-soft); }
    .analytics-page .sr-kpi-value { font-size: clamp(1.1rem, 1.6vw, 1.4rem); font-weight: 700; line-height: 1.25; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; color: var(--an-strong); }
    .analytics-page .sr-kpi-note { font-size: .8rem; line-height: 1.4; color: var(--an-muted); }
    .analytics-page .sr-tone-success { color: rgb(var(--success-600)); }
    .analytics-page .sr-tone-warning { color: rgb(var(--warning-600)); }
    .analytics-page .sr-tone-info { color: rgb(var(--info-600)); }
    .analytics-page .sr-tone-danger { color: rgb(var(--danger-600)); }
    .dark .analytics-page .sr-tone-success { color: rgb(var(--success-400)); }
    .dark .analytics-page .sr-tone-warning { color: rgb(var(--warning-400)); }
    .dark .analytics-page .sr-tone-info { color: rgb(var(--info-400)); }
    .dark .analytics-page .sr-tone-danger { color: rgb(var(--danger-400)); }

    .analytics-page .sr-bars { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: .75rem; }
    .analytics-page .sr-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .3rem .75rem; align-items: baseline; }
    .analytics-page .sr-row-label { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .85rem; color: var(--an-strong); }
    .analytics-page .sr-row-value { white-space: nowrap; font-size: .85rem; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--an-strong); }
    .analytics-page .sr-row-value small { margin-left: .3rem; font-size: .75rem; font-weight: 400; color: var(--an-muted); }
    .analytics-page .sr-bar { grid-column: 1 / -1; display: flex; height: .4rem; border-radius: 4px; overflow: hidden; background: rgb(var(--gray-100)); }
    .dark .analytics-page .sr-bar { background: rgba(255, 255, 255, .08); }
    .analytics-page .sr-bar > span { display: block; height: 100%; background: rgb(var(--primary-500)); }
    .analytics-page .sr-empty { margin: 0; font-size: .85rem; color: var(--an-muted); }

    .analytics-page .sr-table { min-width: 0; font-size: .85rem; }
    .analytics-page .sr-table th { font-size: .75rem; text-transform: none; letter-spacing: 0; }
    .analytics-page .sr-table .num { text-align: right; font-variant-numeric: tabular-nums; }
    .analytics-page .sr-table .wrap { white-space: normal; }
    .analytics-page .sr-table tfoot td { font-weight: 700; border-top: 1px solid rgb(var(--gray-200)); }
    .dark .analytics-page .sr-table tfoot td { border-color: rgba(255, 255, 255, .1); }
    .analytics-page .sr-sub { display: block; font-size: .75rem; color: var(--an-muted); }
    .analytics-page .sr-link { padding: 0; border: 0; background: none; cursor: pointer; text-align: left; color: rgb(var(--primary-600)); font: inherit; font-weight: 600; }
    .analytics-page .sr-link:hover { text-decoration: underline; }
    .dark .analytics-page .sr-link { color: rgb(var(--primary-400)); }

    .analytics-page .sr-recon { display: flex; flex-direction: column; gap: 1rem; padding: 1rem; border-top: 1px solid rgb(var(--gray-200)); background: rgba(var(--gray-950), .02); }
    .dark .analytics-page .sr-recon { border-color: rgba(255, 255, 255, .1); background: rgba(255, 255, 255, .02); }
    .analytics-page .sr-recon-head { display: flex; justify-content: space-between; align-items: baseline; gap: 1rem; color: var(--an-strong); }
    .analytics-page .sr-recon-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); gap: 1rem 2rem; }
    .analytics-page .sr-recon-grid .sr-kpi-label { display: block; margin-bottom: .5rem; }
    .analytics-page .sr-picker { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; }
    .analytics-page .sr-picker-select { flex: 1 1 22rem; max-width: 40rem; }
    .analytics-page .sr-picker-info { flex-basis: 100%; margin: 0; font-size: .85rem; color: var(--an-soft); }
    .analytics-page .sr-picker .sr-link { font-size: .85rem; }

    @media (max-width: 640px) {
        .analytics-page .sr-table { font-size: .8rem; }
        .analytics-page .sr-table th, .analytics-page .sr-table td { padding: .6rem .5rem; }
        .analytics-page .sr-hide-sm { display: none; }
    }
</style>

<div class="sr-stack">
    {{-- Pilih satu advance; kosong = semua advance & expense --}}
    <div class="card">
        <div class="card-body sr-picker">
            <label for="sr-advance-pick" class="sr-kpi-label">Lihat satu advance</label>
            <div class="sr-picker-select">
                <x-filament::input.wrapper>
                    <x-filament::input.select id="sr-advance-pick" wire:model.live="advanceId">
                        <option value="">Semua advance & expense</option>
                        @foreach($advanceOptions as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
            @if($advanceReport)
                <button type="button" class="sr-link" wire:click="$set('advanceId', null)">← Kembali ke semua</button>
                @php $picked = $advanceReport['advance']; @endphp
                @if(filled($picked->keterangan_advance) || $canAdvance)
                    <p class="sr-picker-info">
                        {{ $picked->keterangan_advance }}
                        @if($canAdvance)
                            @if(filled($picked->keterangan_advance)) · @endif<a class="sr-link" href="{{ \App\Filament\Resources\AdvanceResource::getUrl('realisasi', ['record' => $picked]) }}">Buka di halaman Advance</a>
                        @endif
                    </p>
                @endif
            @endif
        </div>
    </div>

    @if($advanceReport)
        @include('filament.pages.partials.advance-report')
    @else
        <p class="sr-period">{{ $report['period'] }}</p>

        {{-- Angka utama --}}
        <div class="top-stats-grid three-stats" style="margin-bottom:0;">
            @foreach($report['cards'] as $card)
                <div class="card stat-mini">
                    <div class="sr-kpi">
                        <span class="sr-kpi-label">{{ $card['label'] }}</span>
                        <span class="sr-kpi-value sr-tone-{{ $card['tone'] }}">{{ empty($card['signed']) ? \App\Helpers\Money::rupiah($card['value']) : \App\Helpers\Money::signed($card['value']) }}</span>
                        <span class="sr-kpi-note">{{ $card['note'] }}</span>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Cocokkan per bulan: uang yang keluar dari rekening dibanding nota yang masuk --}}
        <div class="card">
            <div class="card-header"><h3><x-heroicon-o-calendar class="stat-icon" /> Cocokkan per bulan</h3></div>
            <div class="card-body" style="padding:0;">
                @if(count($report['trend']))
                    @php
                        $openKey = $report['recon']['key'] ?? null;
                        $hasBox  = $report['trend']->first()['kas_kecil'] !== null;
                    @endphp
                    <div class="table-wrapper">
                        <table class="data-table sr-table">
                            <thead>
                                <tr>
                                    <th>Bulan</th>
                                    <th class="num">Masuk</th>
                                    <th class="num">Keluar rekening</th>
                                    <th class="num">Nota</th>
                                    <th class="num">Belum ada nota</th>
                                    <th class="num sr-hide-sm">Mutasi tanpa bukti</th>
                                    @if($hasBox)<th class="num sr-hide-sm">Saldo Kas Kecil</th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($report['trend'] as $month)
                                    @php $gap = $month['bank_out'] - $month['out']; @endphp
                                    <tr>
                                        <td>
                                            <button type="button" class="sr-link" wire:click="$set('reconMonth', '{{ $openKey === $month['key'] ? '' : $month['key'] }}')" aria-expanded="{{ $openKey === $month['key'] ? 'true' : 'false' }}">{{ $month['label'] }}</button>
                                        </td>
                                        <td class="num">{{ $month['in'] > 0 ? $short($month['in']) : '–' }}</td>
                                        <td class="num">{{ $month['bank_out'] > 0 ? $short($month['bank_out']) : '–' }}</td>
                                        <td class="num">{{ $month['out'] > 0 ? $short($month['out']) : '–' }}</td>
                                        <td class="num">
                                            @if(abs($gap) < 1)
                                                <span class="sr-tone-success">cocok</span>
                                            @elseif($gap > 0)
                                                <strong class="sr-tone-warning">{{ $short($gap) }}</strong>
                                            @else
                                                <span class="sr-sub">nota lebih {{ $short(-$gap) }}</span>
                                            @endif
                                        </td>
                                        <td class="num sr-hide-sm">{{ $month['unproven'] ? $month['unproven'] . ' · ' . $short($month['unproven_amount']) : '–' }}</td>
                                        @if($hasBox)<td class="num sr-hide-sm">{{ ($month['kas_kecil'] < 0 ? '-' : '') . $short($month['kas_kecil']) }}</td>@endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if($recon = $report['recon'])
                        <div class="sr-recon">
                            <div class="sr-recon-head">
                                <strong>Rincian {{ $recon['title'] }}</strong>
                                <button type="button" class="sr-link" wire:click="$set('reconMonth', null)">Tutup</button>
                            </div>
                            <div class="sr-recon-grid">
                                <div>
                                    <span class="sr-kpi-label">Keluar rekening {{ $short($recon['bank_out']) }}</span>
                                    @include('filament.pages.partials.spending-bars', ['rows' => $recon['bank']])
                                </div>
                                <div>
                                    <span class="sr-kpi-label">Nota {{ $short($recon['out']) }}</span>
                                    @include('filament.pages.partials.spending-bars', ['rows' => $recon['nota']])
                                </div>
                            </div>
                            @if(count($recon['advances']))
                                <table class="data-table sr-table">
                                    <thead>
                                        <tr><th>Advance dibayar bulan ini</th><th class="num">Dibayar</th><th class="num">Belum ada nota</th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach($recon['advances'] as $row)
                                            <tr>
                                                <td class="wrap">
                                                    <button type="button" class="sr-link" wire:click="$set('advanceId', '{{ $row['advance']->id }}')">{{ $row['advance']->user?->fullName ?? 'Tanpa nama' }}</button>
                                                    <span class="sr-sub">{{ \App\Helpers\ClientLabel::project($row['advance']->project) }}</span>
                                                </td>
                                                <td class="num">{{ $short($row['paid']) }}</td>
                                                <td class="num">{!! $row['missing'] > 0 ? '<strong class="sr-tone-warning">' . e($short($row['missing'])) . '</strong>' : '<span class="sr-tone-success">lengkap</span>' !!}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                            @if($recon['unproven'])
                                <p class="sr-empty">
                                    {{ $recon['unproven'] }} uang keluar di mutasi belum ada buktinya ({{ $short($recon['unproven_amount']) }}).
                                    @if(\App\Filament\Resources\UnprovenPaymentResource::canViewAny())
                                        <a class="sr-link" href="{{ \App\Filament\Resources\UnprovenPaymentResource::getUrl('index', ['tableFilters' => ['bulan' => ['value' => $recon['key']]]]) }}">Lihat dan cocokkan</a>
                                    @endif
                                </p>
                            @endif
                        </div>
                    @endif

                    <p class="sr-sub" style="padding:.75rem 1rem;">Keluar rekening: semua uang keluar yang tercatat di rekening ERP menurut tanggal transfer (bayar advance, expense, gaji, petty cash, dan yang dibayar dari Kas Kecil); petty cash yang pindah ke Kas Kecil tidak dihitung keluar. Nota: expense dan struk realisasi menurut tanggal struk. Belum ada nota: uangnya sudah keluar tapi notanya belum masuk; "nota lebih" biasanya karena uangnya dibayar di bulan sebelumnya. Klik bulan untuk rinciannya.</p>
                @else
                    <p class="sr-empty" style="padding:1rem;">Belum ada uang masuk atau keluar.</p>
                @endif
            </div>
        </div>

        {{-- Uang keluar untuk apa: satu kotak, pilih cara melihatnya --}}
        <div class="card" x-data="{ view: 'kategori' }">
            <div class="card-header"><h3><x-heroicon-o-tag class="stat-icon" /> Uang keluar untuk apa</h3></div>
            <x-filament::tabs contained label="Lihat menurut">
                @foreach(['kategori' => 'Kategori', 'project' => 'Project', 'orang' => 'Orang', 'barang' => 'Barang'] as $key => $label)
                    <x-filament::tabs.item :alpine-active="'view === \'' . $key . '\''" x-on:click="view = '{{ $key }}'">{{ $label }}</x-filament::tabs.item>
                @endforeach
            </x-filament::tabs>
            <div class="card-body">
                <div x-show="view === 'kategori'">@include('filament.pages.partials.spending-bars', ['rows' => $report['categories']])</div>
                <div x-show="view === 'project'" x-cloak>@include('filament.pages.partials.spending-bars', ['rows' => $report['projects']])</div>
                <div x-show="view === 'orang'" x-cloak>@include('filament.pages.partials.spending-bars', ['rows' => $report['people']])</div>
                <div x-show="view === 'barang'" x-cloak>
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
                        <p class="sr-empty">Belum ada pengeluaran di periode ini.</p>
                    @endif
                </div>
            </div>
        </div>

        {{-- Petty cash: yang ditransfer vs yang dipakai (muncul setelah ada petty cash dari mutasi) --}}
        @if(count($report['petty']))
            <div class="card">
                <div class="card-header"><h3><x-heroicon-o-wallet class="stat-icon" /> Petty cash per bulan</h3></div>
                <div class="card-body" style="padding:0;">
                    <div class="table-wrapper">
                        <table class="data-table sr-table">
                            <thead>
                                <tr><th>Bulan</th><th class="num">Diterima</th><th class="num">Expense</th><th class="num">Nota advance</th><th class="num">Sisa / kurang</th></tr>
                            </thead>
                            <tbody>
                                @foreach($report['petty'] as $month)
                                    <tr>
                                        <td>{{ $month['label'] }}</td>
                                        <td class="num">{{ $month['received'] > 0 ? $short($month['received']) : '–' }}</td>
                                        <td class="num">{{ $month['expense'] > 0 ? $short($month['expense']) : '–' }}</td>
                                        <td class="num">{{ $month['nota'] > 0 ? $short($month['nota']) : '–' }}</td>
                                        <td class="num sr-tone-{{ $month['difference'] < 0 ? 'danger' : 'success' }}">{{ abs($month['difference']) < 1 ? 'pas' : ($month['difference'] < 0 ? 'kurang ' : 'sisa ') . $short($month['difference']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="sr-sub" style="padding:.75rem 1rem;">Diterima: transfer berita "petty cash" yang dicatat dari mutasi. Dipakai: expense menurut tanggal bon (tanpa gaji, lembur, fee freelance, dan yang dibayar langsung dari rekening) ditambah nota advance yang tidak dibayar lewat transfer ke vendor.</p>
                </div>
            </div>
        @endif

        {{-- Advance yang notanya belum lengkap; klik nama untuk melihat struknya --}}
        <div class="card">
            <div class="card-header">
                <h3><x-heroicon-o-exclamation-triangle class="stat-icon" /> Advance yang notanya belum lengkap</h3>
                <span class="badge-count">{{ $report['open_count'] }}</span>
            </div>
            <div class="card-body" style="padding:0;">
                @if(count($report['open']))
                    <div class="table-wrapper">
                        <table class="data-table sr-table">
                            <thead>
                                <tr><th>Advance</th><th class="num sr-hide-sm">Dicairkan</th><th class="num sr-hide-sm">Sudah ada nota</th><th class="num">Belum ada nota</th></tr>
                            </thead>
                            <tbody>
                                @foreach($report['open'] as $row)
                                    @php $advance = $row['advance']; @endphp
                                    <tr>
                                        <td class="wrap">
                                            <button type="button" class="sr-link" wire:click="$set('advanceId', '{{ $advance->id }}')">{{ $advance->user?->fullName ?? 'Tanpa nama' }}</button>
                                            <span class="sr-sub">{{ \App\Helpers\ClientLabel::project($advance->project) }}</span>
                                        </td>
                                        <td class="num sr-hide-sm">{{ $short($row['disbursed']) }}</td>
                                        <td class="num sr-hide-sm">{{ $short($row['realized']) }}</td>
                                        <td class="num">
                                            @if($row['overrun'] > 0)
                                                <span class="sr-tone-danger">Lebih {{ $short($row['overrun']) }}</span>
                                            @else
                                                <strong>{{ $short($row['outstanding']) }}</strong>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if($report['open_count'] > count($report['open']))
                        <p class="sr-empty" style="padding:.75rem 1rem;">
                            {{ count($report['open']) }} terbesar dari {{ $report['open_count'] }}.
                            @if($canAdvance)<a class="sr-link" href="{{ \App\Filament\Resources\AdvanceResource::getUrl('index') }}">Lihat semua advance</a>@endif
                        </p>
                    @endif
                @else
                    <p class="sr-empty" style="padding:1rem;">Semua advance yang sudah dicairkan sudah lengkap notanya.</p>
                @endif
            </div>
        </div>

        @if($canExpense || $canAdvance)
            <p class="sr-empty">
                @if($canExpense)<a class="sr-link" href="{{ \App\Filament\Resources\ExpenseResource::getUrl('index') }}">Daftar expense</a>@endif
                @if($canExpense && $canAdvance) · @endif
                @if($canAdvance)<a class="sr-link" href="{{ \App\Filament\Resources\AdvanceResource::getUrl('index') }}">Daftar advance</a>@endif
            </p>
        @endif
    @endif
</div>
