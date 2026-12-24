{{-- Nomor halaman tabel Analytics. --}}
@if($rows->hasPages())
    @php
        [$current, $last, $name] = [$rows->currentPage(), $rows->lastPage(), $rows->getPageName()];
    @endphp
    <div class="pagination" style="padding:1rem;">
        <button type="button" class="pagination-btn @if($current === 1) disabled @endif" aria-label="Halaman sebelumnya" @disabled($current === 1) wire:click="gotoPage({{ $current - 1 }}, '{{ $name }}')">&laquo;</button>
        @for($i = max(1, $current - 2); $i <= min($last, $current + 2); $i++)
            <button type="button" class="pagination-btn @if($i === $current) active @endif" @disabled($i === $current) wire:click="gotoPage({{ $i }}, '{{ $name }}')">{{ $i }}</button>
        @endfor
        <button type="button" class="pagination-btn @if($current === $last) disabled @endif" aria-label="Halaman berikutnya" @disabled($current === $last) wire:click="gotoPage({{ $current + 1 }}, '{{ $name }}')">&raquo;</button>
    </div>
@endif
