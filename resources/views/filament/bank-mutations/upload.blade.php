{{-- Unggah mutasi dari ERP. Logika di App\Filament\Resources\BankMutationResource\Pages\UploadMutations. --}}
@php
    $rupiah  = fn ($amount) => 'Rp ' . number_format(abs((float) $amount), 0, ',', '.');
    $day     = fn ($date) => \Illuminate\Support\Carbon::parse($date)->locale('id')->translatedFormat('j M Y');
    $account = $this->getAccount();
    $status  = [
        'sure'      => ['Pasti', 'success'],
        'review'    => ['Perlu dipilih', 'warning'],
        'recorded'  => ['Sudah tercatat', 'info'],
        'duplicate' => ['Sudah dicatat', 'gray'],
        'fee'       => ['Biaya/bunga bank', 'gray'],
        'other'     => ['Bukan tagihan', 'gray'],
        'none'      => ['Tanpa pasangan', 'danger'],
    ];
@endphp

<x-filament-panels::page>
    <style>
        .um-info { display: grid; gap: .35rem; font-size: .875rem; color: rgb(var(--gray-700)); }
        .um-info strong { color: rgb(var(--gray-950)); }
        .um-warn { color: rgb(var(--warning-700)); }
        .um-scroll { overflow-x: auto; }
        .um-table { width: 100%; min-width: 52rem; border-collapse: collapse; font-size: .875rem; color: rgb(var(--gray-700)); }
        .um-table th { padding: .5rem .75rem; text-align: left; font-size: .75rem; font-weight: 500; color: rgb(var(--gray-500)); border-bottom: 1px solid rgba(var(--gray-950), .08); }
        .um-table td { padding: .75rem; vertical-align: top; border-bottom: 1px solid rgba(var(--gray-950), .06); }
        .um-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .um-table .um-status { min-width: 9.5rem; }
        .um-in { color: rgb(var(--success-700)); }
        .um-small { margin-top: .35rem; font-size: .75rem; line-height: 1.45; color: rgb(var(--gray-500)); }
        .um-actions { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; }
        .dark .um-info, .dark .um-table { color: rgb(var(--gray-200)); }
        .dark .um-info strong { color: #fff; }
        .dark .um-warn { color: rgb(var(--warning-400)); }
        .dark .um-in { color: rgb(var(--success-400)); }
        .dark .um-table th, .dark .um-small { color: rgb(var(--gray-400)); }
        .dark .um-table th, .dark .um-table td { border-color: rgba(255, 255, 255, .08); }
    </style>

    @if(! $rows)
        <x-filament::section>
            <form wire:submit="read" class="grid gap-6">
                {{ $this->form }}

                <div>
                    <x-filament::button type="submit">Baca mutasi</x-filament::button>
                </div>
            </form>
        </x-filament::section>
    @endif

    @if($outcome)
        <x-filament::section>
            <x-slot name="heading">{{ $outcome['recorded'] }} mutasi dicatat</x-slot>
            <div class="um-info">
                @foreach($outcome['lines'] as $line)
                    <div>{{ $line }}</div>
                @endforeach
                <div>Saldo rekening di ERP sekarang <strong>{{ \App\Helpers\Money::signed($outcome['balance']) }}</strong>
                    @if(isset($statement['closing']))
                        · saldo akhir di mutasi {{ $rupiah($statement['closing']) }}
                    @endif
                </div>
                @foreach($outcome['failed'] as $failed)
                    <div class="um-warn">Gagal: {{ $failed['row'] }}: {{ $failed['reason'] }}</div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    @if($rows)
        @php
            $in  = collect($rows)->where('direction', 'in');
            $out = collect($rows)->where('direction', 'out');
            $own = preg_replace('/\D/', '', (string) $account?->account_number);
            $theirs = preg_replace('/\D/', '', (string) ($statement['account_number'] ?? ''));
            $check = $statement['check'] ?? ['status' => 'unknown'];
        @endphp

        <x-filament::section>
            <x-slot name="heading">
                Mutasi {{ trim(($statement['bank'] ?? '') . ' ' . ($statement['account_number'] ?? '')) }}
                @if($statement['holder'] ?? null) a.n. {{ $statement['holder'] }} @endif
            </x-slot>

            <div class="um-info">
                <div>Rekening ERP: <strong>{{ $account?->name ?? '—' }}</strong></div>
                <div>
                    Periode {{ $day($statement['period_start'] ?? min(array_column($rows, 'date'))) }} – {{ $day($statement['period_end'] ?? max(array_column($rows, 'date'))) }}
                    · {{ count($rows) }} transaksi · masuk {{ $in->count() }} ({{ $rupiah($in->sum('amount')) }}) · keluar {{ $out->count() }} ({{ $rupiah($out->sum('amount')) }})
                </div>
                @if($check['status'] === 'ok')
                    <div>Cocok dengan saldo/ringkasan bank: tidak ada baris yang terlewat.</div>
                @elseif($check['status'] === 'mismatch')
                    <div class="um-warn">Tidak cocok dengan saldo/ringkasan bank. Mungkin ada baris yang terlewat atau salah baca; periksa sebelum mencatat.</div>
                @endif
                @if($own !== '' && $theirs !== '' && ! str_contains($own, $theirs) && ! str_contains($theirs, $own))
                    <div class="um-warn">Nomor rekening di mutasi ({{ $statement['account_number'] }}) berbeda dengan rekening ERP ({{ $account?->account_number }}).</div>
                @endif
                @if(($statement['skipped'] ?? 0) > 0)
                    <div class="um-warn">{{ $statement['skipped'] }} baris tidak terbaca dan dilewati.</div>
                @endif
                @if($ai['summary'] ?? null)
                    <div>Diperiksa AI: setuju {{ $ai['summary']['agree'] }} · meragukan {{ $ai['summary']['doubt'] }} · saran baru {{ $ai['summary']['added'] }}</div>
                @elseif($ai['error'] ?? null)
                    <div>Pemeriksaan AI dilewati: {{ $ai['error'] }}</div>
                @endif
            </div>
        </x-filament::section>

        <x-filament::section>
            <div class="um-scroll">
                <table class="um-table">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Keterangan bank</th>
                            <th class="num">Nominal</th>
                            <th>Status</th>
                            <th style="width: 40%;">Dicatat sebagai</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($rows as $index => $row)
                            @php
                                $result     = $results[$index] ?? ['status' => 'none', 'candidates' => [], 'note' => null];
                                [$label, $color] = $status[$result['status']] ?? [$result['status'], 'gray'];
                                $pick       = $picks[$index] ?? '';
                                $candidate  = is_numeric($pick) ? ($result['candidates'][(int) $pick] ?? null) : null;
                                $pickable   = in_array($result['status'], ['sure', 'review', 'recorded', 'fee'], true) && $result['candidates'];
                            @endphp
                            <tr wire:key="row-{{ $upload }}-{{ $index }}">
                                <td style="white-space: nowrap;">{{ $day($row['date']) }}</td>
                                <td>{{ $row['description'] }}</td>
                                <td class="num {{ $row['direction'] === 'in' ? 'um-in' : '' }}">{{ $row['direction'] === 'in' ? '+' : '-' }}{{ $rupiah($row['amount']) }}</td>
                                <td class="um-status"><x-filament::badge :color="$color">{{ $label }}</x-filament::badge></td>
                                <td>
                                    @if($pickable)
                                        <x-filament::input.wrapper>
                                            <x-filament::input.select wire:model.live="picks.{{ $index }}" aria-label="Dicatat sebagai, baris {{ $index + 1 }}">
                                                <option value="">{{ $result['status'] === 'recorded' ? 'Jangan dikaitkan' : 'Jangan dicatat' }}</option>
                                                @foreach($result['candidates'] as $number => $option)
                                                    <option value="{{ $number }}">{{ \Illuminate\Support\Str::limit($option['label'], 110) }}</option>
                                                @endforeach
                                            </x-filament::input.select>
                                        </x-filament::input.wrapper>
                                        @if($result['status'] === 'recorded' && $candidate)
                                            <div class="um-small">Tidak dicatat lagi; tanggal bayarnya disamakan dengan tanggal mutasi.</div>
                                        @elseif($candidate && ($candidate['note'] || $candidate['reasons']))
                                            <div class="um-small">{{ implode(' · ', array_filter([$candidate['note'], ...($candidate['reasons'] ?? [])])) }}</div>
                                        @endif
                                    @else
                                        <div class="um-small" style="margin-top: 0;">{{ $result['note'] ?: '—' }}</div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <div class="um-actions">
            <x-filament::button
                wire:click="record"
                wire:confirm="Catat {{ $this->selectedCount() }} mutasi ke rekening {{ $account?->name }}?"
                :disabled="$this->selectedCount() === 0"
            >
                Catat {{ $this->selectedCount() }} mutasi
            </x-filament::button>
            <x-filament::button color="gray" wire:click="restart">Unggah file lain</x-filament::button>
        </div>
    @endif
</x-filament-panels::page>
