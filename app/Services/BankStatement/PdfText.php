<?php

namespace App\Services\BankStatement;

/**
 * Teks PDF beserta posisinya, tanpa AI dan tanpa paket tambahan: cukup untuk
 * dokumen cetakan sistem seperti e-statement BCA (teks asli, bukan hasil
 * scan). Mendukung FlateDecode, object stream, enkripsi AES-256 (R5) dengan
 * password pembuka kosong, font dengan ToUnicode, dan form XObject.
 *
 * Hasil: per halaman, daftar baris dari atas ke bawah; tiap baris berisi
 * potongan teks urut kiri ke kanan: [['x' => float, 'text' => string], …].
 * null bila PDF tidak bisa dibaca (dienkripsi dengan password, filter lain).
 */
final class PdfText
{
    // Batas isi satu stream setelah dibuka, supaya PDF rusak/berbahaya tidak menghabiskan memori.
    private const MAX_STREAM = 32 * 1024 * 1024;

    private string $data;

    /** @var array<int, mixed> objek yang sudah diurai, per nomor */
    private array $objects = [];

    /** @var array<int, int> posisi "N 0 obj" di file */
    private array $offsets = [];

    private ?string $key = null;

    private int $xrefObject = 0;

    /** @var array<string, array> font per objek, sudah diurai */
    private array $fonts = [];

    /** @var array<int, array{x: float, y: float, text: string}> */
    private array $runs = [];

    /**
     * @return array<int, array<int, array<int, array{x: float, text: string}>>>|null
     */
    public static function lines(string $data): ?array
    {
        try {
            return (new self)->read($data);
        } catch (\Throwable) {
            return null;
        }
    }

    private function read(string $data): ?array
    {
        $this->data = $data;

        preg_match_all('/(?<![\d])(\d+)\s+(\d+)\s+obj\b/', $data, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[1] as $i => [$number]) {
            // Revisi terakhir (pembaruan bertahap) menang.
            $this->offsets[(int) $number] = $matches[0][$i][1] + strlen($matches[0][$i][0]);
        }

        if (preg_match('/\/Encrypt\s+(\d+)\s+\d+\s+R/', $data, $match)) {
            $this->key = $this->fileKey($this->object((int) $match[1]));

            if ($this->key === null) {
                return null;
            }
        }

        // Object stream: isinya objek-objek yang tidak punya "N 0 obj" sendiri.
        foreach (array_keys($this->offsets) as $number) {
            $object = $this->object($number);

            if (is_array($object) && ($object['dict']['Type'] ?? null) === '/ObjStm') {
                $this->unpackObjectStream($object);
            }
        }

        if (! preg_match_all('/\/Root\s+(\d+)\s+\d+\s+R/', $data, $roots)) {
            return null;
        }

        $catalog = $this->resolve(['ref' => (int) end($roots[1])]);
        $pages   = [];

        foreach ($this->pageList($this->resolve($catalog['Pages'] ?? null), null) as [$page, $resources]) {
            $this->runs = [];
            $contents   = $this->resolve($page['Contents'] ?? null);
            $streams    = isset($contents['dict']) || $contents === null ? [$contents] : $contents;
            $content    = implode("\n", array_map(fn ($stream) => $this->streamData($this->resolve($stream)) ?? '', array_filter($streams)));

            $this->interpret($content, $resources, [1, 0, 0, 1, 0, 0]);
            $pages[] = $this->toLines($this->runs);
        }

        return $pages;
    }

    // =================================================================
    // Objek
    // =================================================================

    private function object(int $number): mixed
    {
        if (array_key_exists($number, $this->objects)) {
            return $this->objects[$number];
        }

        if (! isset($this->offsets[$number])) {
            return null;
        }

        $this->objects[$number] = null; // cegah rekursi tanpa akhir
        $offset                 = $this->offsets[$number];
        $value                  = $this->value($this->data, $offset);
        $after                  = $this->skipSpace($this->data, $offset);

        if (is_array($value) && substr($this->data, $after, 6) === 'stream') {
            $start  = $after + 6;
            $start += substr($this->data, $start, 2) === "\r\n" ? 2 : 1;
            $length = $this->resolve($value['Length'] ?? null);
            $raw    = is_int($length) && str_contains(substr($this->data, $start + $length, 20), 'endstream')
                ? substr($this->data, $start, $length)
                : rtrim(substr($this->data, $start, strpos($this->data, 'endstream', $start) - $start), "\r\n");

            $value = ['dict' => $value, 'raw' => $raw, 'number' => $number];

            if (($value['dict']['Type'] ?? null) === '/XRef') {
                $this->xrefObject = $number;
            }
        }

        return $this->objects[$number] = $value;
    }

    private function resolve(mixed $value): mixed
    {
        for ($depth = 0; is_array($value) && isset($value['ref']) && count($value) === 1 && $depth < 20; $depth++) {
            $value = $this->object($value['ref']);
        }

        return $value;
    }

    private function unpackObjectStream(array $stream): void
    {
        $data  = $this->streamData($stream);
        $first = (int) $this->resolve($stream['dict']['First'] ?? 0);

        if ($data === null) {
            return;
        }

        $numbers = preg_split('/\s+/', trim(substr($data, 0, $first)));

        for ($i = 0; $i + 1 < count($numbers); $i += 2) {
            $number = (int) $numbers[$i];

            // Objek yang punya "N 0 obj" sendiri adalah revisi yang lebih baru.
            if (! isset($this->offsets[$number])) {
                $offset                 = $first + (int) $numbers[$i + 1];
                $this->objects[$number] = $this->value($data, $offset);
            }
        }
    }

    /**
     * Isi stream setelah dekripsi dan dekompresi; null bila filternya tidak didukung.
     */
    private function streamData(mixed $stream): ?string
    {
        if (! is_array($stream) || ! isset($stream['raw'])) {
            return null;
        }

        $data    = $stream['raw'];
        $filters = $this->resolve($stream['dict']['Filter'] ?? []);
        $filters = is_array($filters) ? array_map(fn ($filter) => $this->resolve($filter), $filters) : [$filters];

        // Stream XRef tidak pernah dienkripsi; /Crypt (metadata) dibiarkan apa adanya.
        if ($this->key !== null && $stream['number'] !== $this->xrefObject && ! in_array('/Crypt', $filters, true)) {
            $data = openssl_decrypt(substr($data, 16), 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, substr($data, 0, 16));

            if ($data === false) {
                return null;
            }
        }

        foreach ($filters as $filter) {
            $data = match ($filter) {
                '/FlateDecode' => @gzuncompress($data, self::MAX_STREAM) ?: @gzinflate(substr($data, 2), self::MAX_STREAM),
                '/Crypt'       => $data,
                default        => false,
            };

            if ($data === false) {
                return null;
            }
        }

        return $data;
    }

    /**
     * Halaman urut dokumen, dengan Resources yang diwarisi dari induknya.
     *
     * @return array<int, array{0: array, 1: array}>
     */
    private function pageList(mixed $node, ?array $resources, int $depth = 0): array
    {
        if (! is_array($node) || $depth > 30) {
            return [];
        }

        $resources = $this->resolve($node['Resources'] ?? null) ?? $resources ?? [];

        if (($node['Type'] ?? null) === '/Page') {
            return [[$node, $resources]];
        }

        $pages = [];

        foreach ($this->resolve($node['Kids'] ?? []) as $kid) {
            array_push($pages, ...$this->pageList($this->resolve($kid), $resources, $depth + 1));
        }

        return $pages;
    }

    // =================================================================
    // Enkripsi (Standard security handler, AES-256)
    // =================================================================

    private function fileKey(mixed $encrypt): ?string
    {
        // shortcut: hanya AES-256 revisi 5 dengan password pembuka kosong (yang dipakai e-statement BCA); revisi lain jatuh ke AI.
        if (! is_array($encrypt) || (int) ($encrypt['V'] ?? 0) !== 5 || (int) ($encrypt['R'] ?? 0) !== 5) {
            return null;
        }

        $string = fn ($value) => is_array($value) ? ($value['hex'] ?? '') : (string) $value;
        $u      = $string($encrypt['U'] ?? '');
        $ue     = $string($encrypt['UE'] ?? '');

        // U = SHA-256(password + salt validasi) . salt validasi . salt kunci
        if (strlen($u) < 48 || strlen($ue) < 32 || ! hash_equals(substr($u, 0, 32), hash('sha256', substr($u, 32, 8), true))) {
            return null; // perlu password
        }

        $key = openssl_decrypt(substr($ue, 0, 32), 'aes-256-cbc', hash('sha256', substr($u, 40, 8), true), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));

        return $key === false ? null : $key;
    }

    // =================================================================
    // Pengurai nilai PDF
    // =================================================================

    private function skipSpace(string $s, int $i): int
    {
        $length = strlen($s);

        while ($i < $length) {
            if (str_contains(" \t\r\n\f\0", $s[$i])) {
                $i++;
            } elseif ($s[$i] === '%') {
                while ($i < $length && $s[$i] !== "\n" && $s[$i] !== "\r") {
                    $i++;
                }
            } else {
                break;
            }
        }

        return $i;
    }

    /**
     * Satu nilai PDF mulai $i; $i dimajukan ke sesudahnya. Referensi menjadi
     * ['ref' => n], kamus menjadi array asosiatif, nama tetap berawalan "/",
     * operator (di content stream) menjadi ['op' => 'Tj'].
     */
    private function value(string $s, int &$i): mixed
    {
        $i      = $this->skipSpace($s, $i);
        $length = strlen($s);

        if ($i >= $length) {
            return null;
        }

        $c = $s[$i];

        if ($c === '<' && ($s[$i + 1] ?? '') === '<') {
            $i += 2;
            $dict = [];

            while (($i = $this->skipSpace($s, $i)) < $length && substr($s, $i, 2) !== '>>') {
                $key = $this->value($s, $i);

                if (! is_string($key) || $key[0] !== '/') {
                    break;
                }

                $dict[substr($key, 1)] = $this->value($s, $i);
            }

            $i += 2;

            return $dict;
        }

        if ($c === '[') {
            $i++;
            $list = [];

            while (($i = $this->skipSpace($s, $i)) < $length && $s[$i] !== ']') {
                $list[] = $this->value($s, $i);
            }

            $i++;

            return $list;
        }

        if ($c === '(') {
            return $this->literal($s, $i);
        }

        if ($c === '<') {
            $end = strpos($s, '>', $i);
            $end = $end === false ? strlen($s) : $end;
            $hex = preg_replace('/[^0-9a-fA-F]/', '', substr($s, $i + 1, $end - $i - 1));
            $i   = $end + 1;

            return ['hex' => hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex)];
        }

        if ($c === '/') {
            preg_match('/\/[^\s\/\[\]<>(){}%]*/A', $s, $match, 0, $i);
            $i += strlen($match[0]);

            return $match[0];
        }

        if (preg_match('/(\d+)\s+(\d+)\s+R(?![A-Za-z])/A', $s, $match, 0, $i)) {
            $i += strlen($match[0]);

            return ['ref' => (int) $match[1]];
        }

        if (preg_match('/[+-]?(\d+\.?\d*|\.\d+)/A', $s, $match, 0, $i)) {
            $i += strlen($match[0]);

            return str_contains($match[0], '.') ? (float) $match[0] : (int) $match[0];
        }

        preg_match('/[^\s\/\[\]<>(){}%]+|./sA', $s, $match, 0, $i);
        $i += strlen($match[0]);

        return match ($match[0]) {
            'true'  => true,
            'false' => false,
            'null'  => null,
            default => ['op' => $match[0]],
        };
    }

    private function literal(string $s, int &$i): string
    {
        $out    = '';
        $depth  = 0;
        $length = strlen($s);

        for ($i++; $i < $length; $i++) {
            $c = $s[$i];

            if ($c === '\\') {
                $n = $s[++$i] ?? '';

                if (preg_match('/[0-7]{1,3}/A', $s, $octal, 0, $i)) {
                    $out .= chr(octdec($octal[0]) & 0xFF);
                    $i   += strlen($octal[0]) - 1;
                } elseif ($n === "\r") {
                    $i += ($s[$i + 1] ?? '') === "\n" ? 1 : 0;
                } elseif ($n !== "\n") {
                    $out .= ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f"][$n] ?? $n;
                }
            } elseif ($c === '(') {
                $depth++;
                $out .= $c;
            } elseif ($c === ')') {
                if ($depth-- === 0) {
                    $i++;

                    return $out;
                }

                $out .= $c;
            } else {
                $out .= $c;
            }
        }

        return $out;
    }

    // =================================================================
    // Content stream
    // =================================================================

    /**
     * @param  array<int, float>  $ctm
     */
    private function interpret(string $content, array $resources, array $ctm, int $depth = 0): void
    {
        $stack   = [];
        $saved   = [];
        $tm      = $line = [1, 0, 0, 1, 0, 0];
        $font    = null;
        $size    = 1.0;
        $leading = 0.0;
        $spacing = $wordSpacing = 0.0;
        $scale   = 1.0;
        $length  = strlen($content);
        $fonts   = $this->resolve($resources['Font'] ?? []) ?: [];
        $objects = $this->resolve($resources['XObject'] ?? []) ?: [];

        for ($i = 0; ($i = $this->skipSpace($content, $i)) < $length;) {
            $token = $this->value($content, $i);

            if (! is_array($token) || ! isset($token['op'])) {
                $stack[] = $token;

                continue;
            }

            $op = $token['op'];
            $n  = fn (int $k) => (float) (is_numeric($stack[$k] ?? null) ? $stack[$k] : 0);

            switch ($op) {
                case 'q':
                    $saved[] = $ctm;
                    break;
                case 'Q':
                    $ctm = array_pop($saved) ?? $ctm;
                    break;
                case 'cm':
                    $ctm = $this->multiply([$n(0), $n(1), $n(2), $n(3), $n(4), $n(5)], $ctm);
                    break;
                case 'BT':
                    $tm = $line = [1, 0, 0, 1, 0, 0];
                    break;
                case 'Tf':
                    $font = $this->font($fonts[substr((string) ($stack[0] ?? ''), 1)] ?? null);
                    $size = $n(1);
                    break;
                case 'TL':
                    $leading = $n(0);
                    break;
                case 'Tc':
                    $spacing = $n(0);
                    break;
                case 'Tw':
                    $wordSpacing = $n(0);
                    break;
                case 'Tz':
                    $scale = $n(0) / 100;
                    break;
                case 'Td':
                case 'TD':
                    if ($op === 'TD') {
                        $leading = -$n(1);
                    }
                    $tm = $line = $this->multiply([1, 0, 0, 1, $n(0), $n(1)], $line);
                    break;
                case 'Tm':
                    $tm = $line = [$n(0), $n(1), $n(2), $n(3), $n(4), $n(5)];
                    break;
                case 'T*':
                    $tm = $line = $this->multiply([1, 0, 0, 1, 0, -$leading], $line);
                    break;
                case "'":
                case '"':
                    $tm     = $line = $this->multiply([1, 0, 0, 1, 0, -$leading], $line);
                    $string = $stack[count($stack) - 1] ?? '';
                    $tm     = $this->show([$string], $tm, $ctm, $font, $size, $spacing, $wordSpacing, $scale);
                    break;
                case 'Tj':
                    $tm = $this->show([$stack[0] ?? ''], $tm, $ctm, $font, $size, $spacing, $wordSpacing, $scale);
                    break;
                case 'TJ':
                    $tm = $this->show(is_array($stack[0] ?? null) ? $stack[0] : [], $tm, $ctm, $font, $size, $spacing, $wordSpacing, $scale);
                    break;
                case 'Do':
                    $object = $this->resolve($objects[substr((string) ($stack[0] ?? ''), 1)] ?? null);

                    if ($depth < 10 && is_array($object) && ($object['dict']['Subtype'] ?? null) === '/Form') {
                        $matrix = $this->resolve($object['dict']['Matrix'] ?? null);
                        $matrix = is_array($matrix) && count($matrix) === 6 ? array_map('floatval', $matrix) : [1, 0, 0, 1, 0, 0];
                        $inner  = $this->resolve($object['dict']['Resources'] ?? null) ?: $resources;

                        $this->interpret($this->streamData($object) ?? '', $inner, $this->multiply($matrix, $ctm), $depth + 1);
                    }
                    break;
                case 'BI':
                    // Gambar inline: data mentah sampai "EI".
                    $end = preg_match('/\sEI(?=\s|$)/', $content, $match, PREG_OFFSET_CAPTURE, $i) ? $match[0][1] + 3 : $length;
                    $i   = $end;
                    break;
            }

            $stack = [];
        }
    }

    /**
     * Mencatat teks dan mengembalikan matriks teks setelah digeser selebar teksnya.
     */
    private function show(array $parts, array $tm, array $ctm, ?array $font, float $size, float $spacing, float $wordSpacing, float $scale): array
    {
        $text  = '';
        $start = null;
        $font ??= ['wide' => false, 'map' => [], 'widths' => [], 'default' => 500];

        foreach ($parts as $part) {
            if (is_int($part) || is_float($part)) {
                $tm = $this->multiply([1, 0, 0, 1, -$part / 1000 * $size * $scale, 0], $tm);

                // Jarak lebar di dalam TJ dianggap spasi.
                if ($part < -200 && $text !== '' && ! str_ends_with($text, ' ')) {
                    $text .= ' ';
                }

                continue;
            }

            $bytes = is_array($part) ? ($part['hex'] ?? '') : (string) $part;

            foreach ($this->codes($bytes, $font) as $code) {
                $start ??= $this->multiply($tm, $ctm);
                $char    = $font['map'][$code] ?? ($font['wide'] ? '' : mb_convert_encoding(chr($code), 'UTF-8', 'Windows-1252'));
                $text   .= $char;
                $width   = ($font['widths'][$code] ?? $font['default']) / 1000 * $size;
                $advance = ($width + $spacing + ($code === 32 && ! $font['wide'] ? $wordSpacing : 0)) * $scale;
                $tm      = $this->multiply([1, 0, 0, 1, $advance, 0], $tm);
            }
        }

        if ($start !== null && trim($text) !== '') {
            $this->runs[] = ['x' => $start[4], 'y' => $start[5], 'end' => $this->multiply($tm, $ctm)[4], 'text' => $text];
        }

        return $tm;
    }

    /**
     * @return array<int, int>
     */
    private function codes(string $bytes, ?array $font): array
    {
        if ($bytes === '') {
            return [];
        }

        return ($font['wide'] ?? false)
            ? array_values(unpack('n*', strlen($bytes) % 2 ? $bytes . "\0" : $bytes))
            : array_values(unpack('C*', $bytes));
    }

    private function font(mixed $reference): ?array
    {
        $key = is_array($reference) && isset($reference['ref']) ? 'r' . $reference['ref'] : null;

        if ($key !== null && isset($this->fonts[$key])) {
            return $this->fonts[$key];
        }

        $dict = $this->resolve($reference);

        if (! is_array($dict)) {
            return null;
        }

        $wide   = ($dict['Subtype'] ?? null) === '/Type0';
        $map    = $this->toUnicode($this->streamData($this->resolve($dict['ToUnicode'] ?? null)));
        $widths = [];

        if ($wide) {
            $descendant = $this->resolve(($this->resolve($dict['DescendantFonts'] ?? []) ?: [null])[0]);
            $default    = (float) ($this->resolve($descendant['DW'] ?? 1000));
            $list       = $this->resolve($descendant['W'] ?? []) ?: [];

            for ($i = 0; $i < count($list); $i++) {
                $first = (int) $this->resolve($list[$i]);
                $next  = $this->resolve($list[$i + 1] ?? null);

                if (is_array($next)) {
                    foreach (array_values($next) as $k => $width) {
                        $widths[$first + $k] = (float) $this->resolve($width);
                    }
                    $i++;
                } else {
                    for ($code = $first; $code <= (int) $next; $code++) {
                        $widths[$code] = (float) $this->resolve($list[$i + 2] ?? $default);
                    }
                    $i += 2;
                }
            }
        } else {
            $first   = (int) $this->resolve($dict['FirstChar'] ?? 0);
            $default = 500.0;

            foreach (array_values($this->resolve($dict['Widths'] ?? []) ?: []) as $k => $width) {
                $widths[$first + $k] = (float) $this->resolve($width);
            }
        }

        $font = ['wide' => $wide, 'map' => $map, 'widths' => $widths, 'default' => $default];

        if ($key !== null) {
            $this->fonts[$key] = $font;
        }

        return $font;
    }

    /**
     * CMap ToUnicode (bfchar dan bfrange) menjadi kode → teks UTF-8.
     *
     * @return array<int, string>
     */
    private function toUnicode(?string $cmap): array
    {
        if ($cmap === null) {
            return [];
        }

        $map  = [];
        $utf8 = fn (string $hex) => mb_convert_encoding(hex2bin(strlen($hex) % 2 ? '0' . $hex : $hex), 'UTF-8', 'UTF-16BE');

        preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks);

        foreach ($blocks[1] as $block) {
            preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]*)>/', $block, $pairs, PREG_SET_ORDER);

            foreach ($pairs as [, $code, $text]) {
                $map[hexdec($code)] = $utf8($text);
            }
        }

        preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks);

        foreach ($blocks[1] as $block) {
            preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>\s*(<[0-9a-fA-F]+>|\[[^\]]*\])/', $block, $ranges, PREG_SET_ORDER);

            foreach ($ranges as [, $low, $high, $target]) {
                [$low, $high] = [hexdec($low), min(hexdec($high), hexdec($low) + 65535)];

                if ($target[0] === '[') {
                    preg_match_all('/<([0-9a-fA-F]+)>/', $target, $texts);

                    foreach ($texts[1] as $k => $text) {
                        $map[$low + $k] = $utf8($text);
                    }

                    continue;
                }

                $base = hexdec(trim($target, '<>'));

                for ($code = $low; $code <= $high; $code++) {
                    $map[$code] = mb_convert_encoding(pack('N', $base + $code - $low), 'UTF-8', 'UTF-32BE');
                }
            }
        }

        return $map;
    }

    /**
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     * @return array<int, float>  a × b
     */
    private function multiply(array $a, array $b): array
    {
        return [
            $a[0] * $b[0] + $a[1] * $b[2],
            $a[0] * $b[1] + $a[1] * $b[3],
            $a[2] * $b[0] + $a[3] * $b[2],
            $a[2] * $b[1] + $a[3] * $b[3],
            $a[4] * $b[0] + $a[5] * $b[2] + $b[4],
            $a[4] * $b[1] + $a[5] * $b[3] + $b[5],
        ];
    }

    /**
     * Potongan teks dikelompokkan per baris (y berdekatan), atas ke bawah, kiri ke kanan.
     *
     * @param  array<int, array{x: float, y: float, end: float, text: string}>  $runs
     * @return array<int, array<int, array{x: float, end: float, text: string}>>
     */
    private function toLines(array $runs): array
    {
        usort($runs, fn ($a, $b) => [round(-$a['y'], 1), $a['x']] <=> [round(-$b['y'], 1), $b['x']]);

        $lines = [];
        $y     = null;

        foreach ($runs as $run) {
            if ($y === null || abs($run['y'] - $y) > 2) {
                $lines[] = [];
                $y       = $run['y'];
            }

            $lines[array_key_last($lines)][] = ['x' => round($run['x'], 1), 'end' => round($run['end'], 1), 'text' => $run['text']];
        }

        foreach ($lines as &$line) {
            usort($line, fn ($a, $b) => $a['x'] <=> $b['x']);
        }

        return $lines;
    }
}
