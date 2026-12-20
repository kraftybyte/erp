{{-- Laporan satu advance: ringkasan dan semua struknya. $advanceReport = AnalyticsDashboard::getAdvanceReport(). --}}
@php
    $advance = $advanceReport['advance'];
@endphp

<div class="card">
    <div class="card-header">
        <h3><x-heroicon-o-document-text class="stat-icon" /> Advance #{{ $advance->id }}</h3>
        @if(\App\Filament\Resources\AdvanceResource::canViewAny())
            <a class="sr-link" href="{{ \App\Filament\Resources\AdvanceResource::getUrl('realisasi', ['record' => $advance]) }}">Buka realisasi</a>
        @endif
    </div>
    <div class="card-body sr-summary">
        <p>{{ $advance->user?->fullName ?? 'Tanpa nama' }} · {{ \App\Helpers\ClientLabel::project($advance->project) }}</p>
        <p>
            {{ $advance->category ?: 'Tanpa kategori' }}@if(filled($advance->keterangan_advance)) · {{ $advance->keterangan_advance }}@endif
            @if($advanceReport['range'])<br>Tanggal struk {{ $advanceReport['range'] }}@endif
        </p>
    </div>
</div>

<div class="top-stats-grid" style="margin-bottom:0;">
    @foreach($advanceReport['cards'] as $card)
        <div class="card stat-mini">
            <div class="sr-kpi">
                <span class="sr-kpi-label">{{ $card['label'] }}</span>
                <span class="sr-kpi-value sr-tone-{{ $card['tone'] }}">{{ \App\Helpers\Money::rupiah($card['value']) }}</span>
                <span class="sr-kpi-note">{{ $card['note'] }}</span>
            </div>
        </div>
    @endforeach
</div>

<div class="card">
    <div class="card-header">
        <h3><x-heroicon-o-receipt-percent class="stat-icon" /> Struk</h3>
        <span class="badge-count">{{ count($advanceReport['items']) }}</span>
    </div>
    <div class="card-body" style="padding:0;">
        @if(count($advanceReport['items']))
            <div class="table-wrapper">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Tanggal struk</th>
                            <th>Item</th>
                            <th style="text-align:right;">Qty</th>
                            <th style="text-align:right;">Harga</th>
                            <th style="text-align:right;">Subtotal</th>
                            <th>Bukti</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($advanceReport['items'] as $item)
                            <tr>
                                <td style="white-space:nowrap;">
                                    {{ $item['date'] ? \Carbon\Carbon::parse($item['date'])->locale('id')->translatedFormat('j M Y') : '-' }}
                                    @unless($item['dated'])<span class="sr-cell-sub">tanggal batch {{ $item['batch'] }}</span>@endunless
                                </td>
                                <td>
                                    {{ $item['name'] }}
                                    @if($item['description'] !== '')<span class="sr-cell-sub">{{ $item['description'] }}</span>@endif
                                </td>
                                <td style="text-align:right;">{{ \App\Helpers\Money::qty($item['qty']) }}</td>
                                <td style="text-align:right; white-space:nowrap;">{{ \App\Helpers\Money::rupiah($item['price']) }}</td>
                                <td style="text-align:right; white-space:nowrap; font-weight:600;">{{ \App\Helpers\Money::rupiah($item['amount']) }}</td>
                                <td style="white-space:nowrap;">
                                    @forelse($item['files'] as $file)
                                        <a class="sr-link" href="{{ $file['url'] }}" target="_blank" rel="noopener" title="{{ $file['name'] }}">Lihat{{ count($item['files']) > 1 ? ' ' . $loop->iteration : '' }}</a>@if(! $loop->last) · @endif
                                    @empty
                                        <span class="sr-cell-sub">-</span>
                                    @endforelse
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="4" style="font-weight:600;">Total nota</td>
                            <td style="text-align:right; white-space:nowrap; font-weight:700;">{{ \App\Helpers\Money::rupiah(collect($advanceReport['items'])->sum('amount')) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            @if($advanceReport['undated'] > 0)
                <p class="sr-kpi-note" style="padding:.75rem 1rem 1rem;">{{ $advanceReport['undated'] }} struk tanpa tanggal struk memakai tanggal batch-nya diunggah.</p>
            @endif
        @else
            <p class="sr-empty" style="padding:1rem;">Belum ada struk untuk advance ini.</p>
        @endif
    </div>
</div>
