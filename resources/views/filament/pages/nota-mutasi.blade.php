@php
    $rp = fn ($value) => ($value < 0 ? '−' : '') . \App\Helpers\Money::rupiah(abs($value));
    $tanggal = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->locale('id')->translatedFormat('j M') : '—';
    $status = ['mutasi' => 'Ada di mutasi', 'advance' => 'Lewat transfer advance', 'kas_kecil' => 'Dibayar Kas Kecil', 'erp' => 'Belum dicocokkan ke mutasi', 'belum' => 'Belum ada pembayaran'];
    $selisih = $figures['difference'];
@endphp

<x-filament-panels::page>
    {{-- Hanya tata letak; warna dari variabel tema Filament (Tailwind di
         public/build tidak dikompilasi ulang, kelas utilitas baru tidak ada). --}}
    <style>
        .nm-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem 1.5rem; }
        .nm-month { display: flex; align-items: center; gap: .25rem; }
        .nm-month strong { min-width: 9rem; text-align: center; font-weight: 600; color: rgb(var(--gray-950)); }
        .nm-check { display: inline-flex; align-items: center; gap: .5rem; font-size: .875rem; color: rgb(var(--gray-700)); cursor: pointer; }
        .nm-verdict { margin: 0 0 1rem; font-size: 1.125rem; font-weight: 600; color: rgb(var(--warning-700)); }
        .nm-verdict.is-ok { color: rgb(var(--success-700)); }
        .nm-figures { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: 1.25rem 1.5rem; }
        .nm-figures dt, .nm-explain { font-size: .875rem; color: rgb(var(--gray-600)); }
        .nm-figures dd { margin: .25rem 0 0; font-size: 1.375rem; line-height: 2rem; font-weight: 600; color: rgb(var(--gray-950)); font-variant-numeric: tabular-nums; }
        .nm-explain { margin: 1rem 0 0; line-height: 1.5; }
        .nm-wrap { overflow-x: auto; margin: -.5rem 0; }
        .nm-table { width: 100%; min-width: 54rem; font-size: .875rem; border-collapse: collapse; }
        .nm-table th { padding: .5rem .75rem .5rem 0; text-align: left; font-weight: 500; color: rgb(var(--gray-600)); white-space: nowrap; }
        .nm-table td { padding: .625rem .75rem .625rem 0; border-top: 1px solid rgba(var(--gray-950), .08); color: rgb(var(--gray-950)); vertical-align: top; overflow-wrap: anywhere; }
        .nm-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .nm-table .num + :not(.num) { padding-left: .75rem; }
        .nm-table .day, .nm-table .is-open { white-space: nowrap; }
        .nm-table small { display: block; font-size: .8125rem; color: rgb(var(--gray-600)); }
        .nm-table a, .nm-explain a { color: rgb(var(--primary-600)); font-weight: 500; }
        .nm-table a:hover, .nm-explain a:hover { text-decoration: underline; }
        .nm-table .is-open { color: rgb(var(--warning-700)); font-weight: 500; }
        .nm-table tfoot td { font-weight: 600; }
        .dark .nm-month strong, .dark .nm-figures dd, .dark .nm-table td { color: #fff; }
        .dark .nm-check, .dark .nm-figures dt, .dark .nm-explain, .dark .nm-table th, .dark .nm-table small { color: rgb(var(--gray-300)); }
        .dark .nm-table td { border-color: rgba(255, 255, 255, .1); }
        .dark .nm-table a, .dark .nm-explain a { color: rgb(var(--primary-400)); }
        .dark .nm-verdict, .dark .nm-table .is-open { color: rgb(var(--warning-400)); }
        .dark .nm-verdict.is-ok { color: rgb(var(--success-400)); }
    </style>

    <div class="flex flex-col gap-6">
        <div class="nm-bar">
            <div class="nm-month">
                <x-filament::icon-button icon="heroicon-m-chevron-left" color="gray" wire:click="geserBulan(-1)" label="Bulan sebelumnya" />
                <strong>{{ $periode }}</strong>
                <x-filament::icon-button icon="heroicon-m-chevron-right" color="gray" wire:click="geserBulan(1)" label="Bulan berikutnya" />
            </div>

            <label class="nm-check">
                <x-filament::input.checkbox wire:model.live="belumAda" />
                Hanya yang belum ada di mutasi
            </label>
        </div>

        <x-filament::section>
            <p @class(['nm-verdict', 'is-ok' => $balanced && $uploaded])>
                @if ($balanced && $uploaded)
                    Balance: semua uang keluar di mutasi {{ $periode }} sama dengan notanya.
                @elseif (! $uploaded)
                    Belum ada mutasi {{ $periode }}. Unggah mutasinya dulu supaya bisa dibandingkan dengan nota.
                @elseif (abs($selisih) < 1)
                    Totalnya sama, tapi masih ada yang belum cocok satu per satu.
                @else
                    Belum balance: {{ $selisih > 0 ? 'mutasi lebih besar dari nota' : 'nota lebih besar dari mutasi' }}, selisih {{ $rp(abs($selisih)) }}.
                @endif
            </p>
            <dl class="nm-figures">
                <div><dt>Keluar di mutasi bank</dt><dd>{{ $rp($figures['mutasi']) }}</dd></div>
                <div><dt>Total nota (realisasi)</dt><dd>{{ $rp($figures['nota']) }}</dd></div>
                <div><dt>Nota belum ada di mutasi</dt><dd>{{ $rp($figures['unmatched']) }}</dd></div>
                <div><dt>Di mutasi, belum dicatat</dt><dd>{{ $rp($figures['unproven']) }}</dd></div>
            </dl>
            <p class="nm-explain">
                Mutasi dihitung menurut tanggal bank (tanpa biaya bank, dikurangi sisa advance yang dikembalikan), nota menurut tanggal struk.
                @if ($figures['unproven'] > 0 && \App\Filament\Resources\UnprovenPaymentResource::canViewAny())
                    Yang belum dicatat ikut dihitung di mutasi: <a href="{{ \App\Filament\Resources\UnprovenPaymentResource::getUrl() }}">unggah struknya di Pembayaran tanpa bukti</a>.
                @endif
            </p>
        </x-filament::section>

        <x-filament::tabs label="Daftar transaksi">
            @foreach (['selisih' => ['Yang tidak cocok', $differences], 'nota' => ['Semua nota', $nota], 'keluar' => ['Uang keluar di ERP', $out], 'masuk' => ['Uang masuk & invoice', $in]] as $key => [$label, $list])
                <x-filament::tabs.item :active="$tab === $key" wire:click="$set('tab', '{{ $key }}')" :badge="$list->count() ?: null">{{ $label }}</x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>

        <x-filament::section>
            @if ($rows->isEmpty())
                <p class="nm-explain" style="margin: 0">
                    {{ $belumAda ? "Tidak ada baris yang belum ada di mutasi pada {$periode}." : ($tab === 'selisih' ? "Tidak ada selisih pada {$periode}." : "Belum ada data pada {$periode}.") }}
                </p>
            @elseif ($tab === 'selisih')
                <div class="nm-wrap">
                    <table class="nm-table">
                        <thead><tr><th>Pengajuan</th><th class="num">Mutasi</th><th class="num">Nota</th><th class="num">Selisih</th><th>Di mutasi?</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr wire:key="d-{{ $row['key'] }}">
                                    <td>
                                        @if ($url = $this::sourceUrl($row['key']))<a href="{{ $url }}">{{ $row['label'] }}</a>@else{{ $row['label'] }}@endif
                                        <small>{{ $row['reason'] }}</small>
                                    </td>
                                    <td class="num">{{ $rp($row['out']) }}</td>
                                    <td class="num">{{ $rp($row['nota']) }}</td>
                                    <td class="num">{{ $rp($row['difference']) }}</td>
                                    <td @class(['is-open' => $row['matched'] < $row['expected']])>
                                        {{ match (true) {
                                            $row['expected'] === 0 => 'Dibayar Kas Kecil',
                                            $row['matched'] === $row['expected'] => 'Ada',
                                            $row['matched'] === 0 => 'Belum',
                                            default => "Sebagian ({$row['matched']} dari {$row['expected']} baris)",
                                        } }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr><td>Total</td><td class="num">{{ $rp($rows->sum('out')) }}</td><td class="num">{{ $rp($rows->sum('nota')) }}</td><td class="num">{{ $rp($rows->sum('difference')) }}</td><td></td></tr></tfoot>
                    </table>
                </div>
            @else
                <div class="nm-wrap">
                    <table class="nm-table">
                        <thead>
                            <tr>
                                <th>Tanggal</th>
                                <th>{{ ['nota' => 'Nota', 'keluar' => 'Transaksi', 'masuk' => 'Transaksi'][$tab] }}</th>
                                <th>{{ $tab === 'nota' ? 'Project' : 'Rekening' }}</th>
                                <th class="num">Nominal</th>
                                <th>{{ $tab === 'masuk' ? 'Invoice' : 'Bukti' }}</th>
                                <th>Di mutasi?</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $index => $row)
                                <tr wire:key="{{ $tab }}-{{ $index }}">
                                    <td class="day">{{ $tanggal($row['date']) }}</td>
                                    <td>
                                        {{ $row['label'] ?: '—' }}
                                        @if (($row['key'] ?? null) && ($url = $this::sourceUrl($row['key'])))
                                            <small><a href="{{ $url }}">{{ ucfirst(str_replace(':', ' #', $row['key'])) }}</a></small>
                                        @endif
                                        @if ($row['note'] ?? null)<small>{{ $row['note'] }}</small>@endif
                                    </td>
                                    <td>{{ $row['project'] ?? $row['account'] }}</td>
                                    <td class="num">{{ $rp($row['amount']) }}</td>
                                    <td>
                                        @if ($tab === 'masuk')
                                            @if ($row['invoice'])
                                                <a href="{{ \App\Filament\Resources\InvoiceResource::getUrl('view', ['record' => $row['invoice']]) }}">{{ $row['invoice']->uuid }}</a>
                                                <small>{{ \App\Helpers\ClientLabel::invoice($row['invoice']) }}</small>
                                            @else
                                                —
                                            @endif
                                        @else
                                            @forelse ($row['files'] as $file)
                                                <a href="{{ $file }}" target="_blank" rel="noopener">{{ count($row['files']) > 1 ? 'Lihat ' . $loop->iteration : 'Lihat' }}</a>
                                            @empty
                                                @switch($row['proof'] ?? 'belum')
                                                    @case('ada') Nota di advance @break
                                                    @case('tidak_perlu') — @break
                                                    @default <span class="is-open">Belum ada</span>
                                                @endswitch
                                            @endforelse
                                        @endif
                                    </td>
                                    <td>
                                        <span @class(['is-open' => in_array($row['status'], ['erp', 'belum'], true)])>{{ $status[$row['status']] }}</span>
                                        @if ($row['mutation'])
                                            <small>{{ $tanggal($row['mutation']['date']) }} · {{ $rp($row['mutation']['amount']) }} · {{ \Illuminate\Support\Str::limit($row['mutation']['description'], 60) }}</small>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr><td></td><td>{{ $tab === 'keluar' ? 'Total tercatat di ERP' : 'Total' }}</td><td></td><td class="num">{{ $rp($rows->reject(fn ($row) => str_starts_with($row['key'] ?? '', 'tanpa-bukti'))->sum('amount')) }}</td><td></td><td></td></tr></tfoot>
                    </table>
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
