{{-- Export PDF bersama (DomPDF). $sections disusun App\Services\ReportPdfBuilder. --}}
@php
    $colors = \App\Services\ReportPdf::COLORS;
    $rp     = fn ($value) => ($value < 0 ? '-' : '') . 'Rp' . number_format(abs((float) $value), 0, ',', '.');
    $day    = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->locale('id')->translatedFormat('j M Y') : '-';
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>{{ $sections[0]['title'] }}</title>
    <style>
        @foreach([500 => 'Medium', 600 => 'SemiBold', 700 => 'Bold'] as $weight => $file)
        @font-face { font-family: 'Figtree'; font-weight: {{ $weight === 500 ? 'normal' : $weight }}; src: url('{{ resource_path("fonts/figtree/Figtree-{$file}.ttf") }}') format('truetype'); }
        @endforeach
        @page { margin: 98px 57px 66px; }
        body { font-family: 'Figtree', 'DejaVu Sans', sans-serif; font-size: 12px; line-height: 1.25; color: #222; margin: 0; }
        header { position: fixed; top: -58px; left: 0; right: 0; height: 36px; }
        header img { max-height: 36px; max-width: 200px; }
        header .date { position: absolute; right: 0; top: 8px; color: #6b7280; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td, th { vertical-align: top; padding: 0; text-align: left; }
        h1 { font-size: 25px; font-weight: 700; margin: 0; line-height: 1.15; }
        h2 { font-size: 17px; font-weight: 700; margin: 26px 0 10px; }
        .muted { color: #6b7280; }
        .late { color: #d6007f; font-weight: 700; }
        .hero { font-size: 50px; font-weight: 700; line-height: 1.1; margin: 4px 0 12px; }
        .bar { position: relative; height: 32px; margin-bottom: 14px; }
        .bar div { position: absolute; top: 0; height: 32px; }
        .dot { display: inline-block; width: 10px; height: 10px; border-radius: 5px; margin-right: 6px; }
        .part { font-size: 19px; font-weight: 700; }
        .small { font-size: 10.5px; }
        .bars td { padding: 4px 0; vertical-align: middle; }
        .bars .track { position: relative; height: 14px; }
        .bars .track div { position: absolute; top: 0; height: 14px; }
        .num { text-align: right; white-space: nowrap; }
        .strong { font-weight: 600; }
        .lists p { margin: 0 14px 9px 0; }
        .rows { margin-top: 14px; font-size: 11px; }
        .rows th { font-weight: normal; color: #6b7280; padding: 0 8px 7px 0; border-bottom: 1.5px solid #222; }
        .rows td { padding: 8px 8px 8px 0; border-bottom: 1px solid #d9dce1; word-wrap: break-word; }
        .rows tr { page-break-inside: avoid; }
        .rows .num { padding-right: 0; padding-left: 6px; }
        .total { margin-top: 12px; font-size: 13px; font-weight: 700; }
        .new-page { page-break-before: always; }
    </style>
</head>
<body>
    <header>
        @if($logo)<img src="{{ $logo }}" alt="Logo">@endif
        <span class="date">{{ $date }}</span>
    </header>

    @foreach($sections as $section)
        @php
            $format = ($section['unit'] ?? null) ? fn ($value) => number_format($value, 0, ',', '.') . ' ' . $section['unit'] : $rp;
            $whole  = max(array_sum(array_map(fn ($part) => max($part['value'], 0), $section['parts'])), 0);
        @endphp
        <div @class(['new-page' => ! $loop->first])>
            <h1>{{ $section['title'] }}</h1>
            @if(filled($section['subtitle'] ?? null))<div class="muted" style="margin-top: 4px;">{{ $section['subtitle'] }}</div>@endif
            <div class="hero">{{ $format($section['total']) }}</div>

            @if($whole > 0)
                @php
                    $shown = array_filter($section['parts'], fn ($part) => $part['value'] > 0);
                    $left  = 0;
                @endphp
                <div class="bar">
                    @foreach($shown as $i => $part)
                        @php $width = $part['value'] / $whole * 100; @endphp
                        <div style="left: {{ round($left, 3) }}%; width: {{ round(max($width - ($loop->last ? 0 : 0.3), 0.3), 3) }}%; background: {{ $colors[$i] }}; border-radius: {{ $loop->first ? 7 : 0 }}px {{ $loop->last ? 7 : 0 }}px {{ $loop->last ? 7 : 0 }}px {{ $loop->first ? 7 : 0 }}px;"></div>
                        @php $left += $width; @endphp
                    @endforeach
                </div>
            @endif

            <table>
                <tr>
                    @foreach($section['parts'] as $i => $part)
                        <td style="padding-right: 12px;">
                            <span class="dot" style="background: {{ $colors[$i] }};"></span>{{ $part['label'] }}
                            <div class="part">{{ $format($part['value']) }}</div>
                            @if(filled($part['note'] ?? null))<div class="muted small">{{ $part['note'] }}</div>@endif
                        </td>
                    @endforeach
                </tr>
            </table>

            @foreach($section['bars'] ?? [] as $group)
                @continue(empty($group['rows']))
                @php $max = max(array_map(fn ($row) => array_sum($row['values']), $group['rows'])) ?: 1; @endphp
                <h2>{{ $group['title'] }}</h2>
                <table class="bars">
                    @foreach($group['rows'] as $row)
                        <tr>
                            <td style="width: 39%; padding-right: 10px;">{{ $row['label'] }}</td>
                            <td style="width: 43%;">
                                <div class="track">
                                    @php $left = 0; @endphp
                                    @foreach($row['values'] as $i => $value)
                                        @continue($value <= 0)
                                        <div style="left: {{ round($left, 3) }}%; width: {{ round($value / $max * 100, 3) }}%; background: {{ $colors[$i] }};"></div>
                                        @php $left += $value / $max * 100; @endphp
                                    @endforeach
                                </div>
                            </td>
                            <td class="num strong" style="width: 18%;">{{ $format(array_sum($row['values'])) }}</td>
                        </tr>
                    @endforeach
                </table>
            @endforeach

            @if($lists = array_filter($section['lists'] ?? [], fn ($list) => $list['items'] !== []))
                <table class="lists">
                    <tr>
                        @foreach($lists as $list)
                            <td style="width: 50%;">
                                <h2>{{ $list['title'] }}</h2>
                                @foreach($list['items'] as [$amount, $text, $detail])
                                    <p><span class="strong">{{ $rp($amount) }}</span>, {{ $text }}<br>{{ $detail }}</p>
                                @endforeach
                            </td>
                        @endforeach
                        @if(count($lists) === 1)<td></td>@endif
                    </tr>
                </table>
            @endif
        </div>

        @foreach($section['tables'] as $table)
            @continue($table['rows'] === [])
            <div class="new-page">
                <h1>{{ $table['title'] }}</h1>
                @if($table['late'] ?? false)
                    <div class="muted" style="margin-top: 5px;">Tanggal <span class="late">berwarna</span> berarti sudah lewat jatuh tempo.</div>
                @elseif(filled($table['note'] ?? null))
                    <div class="muted" style="margin-top: 5px;">{{ $table['note'] }}</div>
                @endif

                {{-- DomPDF lambat untuk satu tabel yang sangat panjang, jadi dipecah per 100 baris; judul kolom diulang. --}}
                @foreach(array_chunk($table['rows'], 100) as $rows)
                    <table class="rows" @if(! $loop->first) style="margin-top: 7px;" @endif>
                        <colgroup>@foreach($table['columns'] as $column)<col style="width: {{ $column[1] }}%;">@endforeach</colgroup>
                        <thead>
                            <tr>@foreach($table['columns'] as $column)<th @class(['num' => in_array($column[2], ['money', 'soft'])]) style="width: {{ $column[1] }}%;">{{ $column[0] }}</th>@endforeach</tr>
                        </thead>
                        <tbody>
                            @foreach($rows as $row)
                                <tr>
                                    @foreach($table['columns'] as $c => $column)
                                        @php $value = $row[$c]; @endphp
                                        @switch($column[2])
                                            @case('money') <td class="num strong" style="width: {{ $column[1] }}%;">{{ $value === null ? '-' : $rp($value) }}</td> @break
                                            @case('soft') <td class="num muted" style="width: {{ $column[1] }}%;">{{ $value === null ? '-' : $rp($value) }}</td> @break
                                            @case('date') <td style="width: {{ $column[1] }}%;">{{ $day($value) }}</td> @break
                                            @case('due') <td style="width: {{ $column[1] }}%;"><span @class(['late' => $value && \Illuminate\Support\Carbon::parse($value)->lt(today())])>{{ $day($value) }}</span></td> @break
                                            @case('strong') <td class="strong" style="width: {{ $column[1] }}%;">{{ $value }}</td> @break
                                            @default <td style="width: {{ $column[1] }}%;">{{ filled($value) ? $value : '-' }}</td>
                                        @endswitch
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endforeach

                @if(isset($table['total']))
                    <table class="total"><tr><td>{{ $table['total'][0] }}</td><td class="num">{{ $rp($table['total'][1]) }}</td></tr></table>
                @endif
            </div>
        @endforeach
    @endforeach
</body>
</html>
