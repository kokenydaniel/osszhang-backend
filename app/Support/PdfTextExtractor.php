<?php

namespace App\Support;

/**
 * Robust, safe text extraction for provider bill PDFs.
 *
 * Handles FlateDecode / ASCII85Decode / ASCIIHexDecode / RunLengthDecode
 * filter chains, literal and hex strings, Tj/TJ/'/" operators, legacy
 * CP1250 text, UTF-16BE text, and subset fonts through their embedded
 * ToUnicode CMaps (bfchar/bfrange) — the usual reason a real provider
 * PDF yields glyph codes instead of readable text. Nothing is executed
 * and embedded actions/JavaScript are ignored. Scanned/image PDFs are
 * handled by PdfImageExtractor instead.
 */
final class PdfTextExtractor
{
    private const MAX_STREAMS = 128;

    private const MAX_INFLATED_BYTES = 8 * 1024 * 1024;

    private const MAX_TEXT_CHARS = 20000;

    /** @return array<int, array{dictionary:string, raw:string}> */
    public static function streams(string $pdfBytes): array
    {
        $streams = [];
        $offset = 0;
        while (count($streams) < self::MAX_STREAMS
            && ($start = strpos($pdfBytes, 'stream', $offset)) !== false) {
            // Skip the 'stream' inside 'endstream'.
            if ($start >= 3 && substr($pdfBytes, $start - 3, 3) === 'end') {
                $offset = $start + 6;
                continue;
            }
            $dataStart = $start + strlen('stream');
            if (substr($pdfBytes, $dataStart, 2) === "\r\n") {
                $dataStart += 2;
            } elseif (($pdfBytes[$dataStart] ?? '') === "\n" || ($pdfBytes[$dataStart] ?? '') === "\r") {
                $dataStart += 1;
            }
            $end = strpos($pdfBytes, 'endstream', $dataStart);
            if ($end === false) {
                break;
            }
            $raw = substr($pdfBytes, $dataStart, $end - $dataStart);
            $raw = rtrim($raw, "\r\n");
            $offset = $end + strlen('endstream');
            $before = substr($pdfBytes, max(0, $start - 4096), min(4096, $start));
            $objPos = strrpos($before, 'obj');
            $dictionary = $objPos === false ? $before : substr($before, $objPos);
            $streams[] = ['dictionary' => $dictionary, 'raw' => $raw];
        }

        return $streams;
    }

    /** @return string[] filter names in stream order */
    public static function filters(string $dictionary): array
    {
        if (! preg_match('/\/Filter\s*(\[[^\]]*\]|\/[A-Za-z0-9]+)/', $dictionary, $m)) {
            return [];
        }
        preg_match_all('/\/([A-Za-z0-9]+)/', $m[1], $names);

        return $names[1] ?? [];
    }

    public static function decodeStream(string $dictionary, string $raw): ?string
    {
        $data = $raw;
        foreach (self::filters($dictionary) as $filter) {
            $data = match ($filter) {
                'FlateDecode', 'Fl' => self::inflate($data),
                'ASCII85Decode', 'A85' => self::ascii85($data),
                'ASCIIHexDecode', 'AHx' => self::asciiHex($data),
                'RunLengthDecode', 'RL' => self::runLength($data),
                default => null,
            };
            if ($data === null) {
                return null;
            }
            if (strlen($data) > self::MAX_INFLATED_BYTES) {
                return null;
            }
        }

        return $data;
    }

    private static function inflate(string $data): ?string
    {
        $trimmed = trim($data);
        $out = @gzuncompress($trimmed, self::MAX_INFLATED_BYTES);
        if ($out === false) {
            $out = @gzinflate($trimmed, self::MAX_INFLATED_BYTES);
        }
        if ($out === false) {
            $out = @gzdecode($trimmed, self::MAX_INFLATED_BYTES);
        }

        return $out === false ? null : $out;
    }

    private static function ascii85(string $data): ?string
    {
        $data = preg_replace('/\s+/', '', $data) ?? '';
        $data = preg_replace('/^<~/', '', $data) ?? $data;
        $data = preg_replace('/~>$/', '', $data) ?? $data;
        $out = '';
        $group = [];
        foreach (str_split($data) as $char) {
            if ($char === 'z' && $group === []) {
                $out .= "\0\0\0\0";
                continue;
            }
            $value = ord($char) - 33;
            if ($value < 0 || $value > 84) {
                return null;
            }
            $group[] = $value;
            if (count($group) === 5) {
                $num = 0;
                foreach ($group as $digit) {
                    $num = $num * 85 + $digit;
                }
                $out .= pack('N', $num);
                $group = [];
            }
        }
        if ($group !== []) {
            $count = count($group);
            while (count($group) < 5) {
                $group[] = 84;
            }
            $num = 0;
            foreach ($group as $digit) {
                $num = $num * 85 + $digit;
            }
            $out .= substr(pack('N', $num), 0, $count - 1);
        }

        return $out;
    }

    private static function asciiHex(string $data): ?string
    {
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', explode('>', $data)[0]) ?? '';
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }

        return $hex === '' ? '' : (hex2bin($hex) ?: null);
    }

    private static function runLength(string $data): string
    {
        $out = '';
        $i = 0;
        $length = strlen($data);
        while ($i < $length) {
            $len = ord($data[$i++]);
            if ($len === 128) {
                break;
            }
            if ($len < 128) {
                $out .= substr($data, $i, $len + 1);
                $i += $len + 1;
            } else {
                $out .= str_repeat($data[$i] ?? "\0", 257 - $len);
                $i++;
            }
        }

        return $out;
    }

    public static function isEncrypted(string $pdfBytes): bool
    {
        return str_contains($pdfBytes, '/Encrypt');
    }

    public static function extract(string $pdfBytes): string
    {
        if (! str_starts_with($pdfBytes, '%PDF-')) {
            return '';
        }
        $streams = self::streams($pdfBytes);
        $decoded = [];
        foreach ($streams as $stream) {
            if (str_contains($stream['dictionary'], '/Subtype /Image')
                || str_contains($stream['dictionary'], '/Subtype/Image')) {
                continue;
            }
            $content = self::decodeStream($stream['dictionary'], $stream['raw']);
            if ($content !== null && $content !== '') {
                $decoded[] = $content;
            }
        }
        $toUnicode = self::toUnicodeMap($decoded);

        $texts = [];
        foreach ($decoded as $content) {
            if (! preg_match('/\b(Tj|TJ)\b/', $content) && ! str_contains($content, "Tj") && ! str_contains($content, 'TJ')) {
                continue;
            }
            $text = self::textFromContentStream($content, $toUnicode);
            if (trim($text) !== '') {
                $texts[] = $text;
            }
            if (mb_strlen(implode("\n", $texts)) >= self::MAX_TEXT_CHARS) {
                break;
            }
        }

        $joined = implode("\n", $texts);
        $joined = preg_replace('/[^\P{C}\n\t]+/u', ' ', $joined) ?? '';
        $joined = preg_replace('/[ \t]+/', ' ', $joined) ?? '';
        $joined = preg_replace('/\n{3,}/', "\n\n", $joined) ?? '';

        return mb_substr(trim($joined), 0, self::MAX_TEXT_CHARS);
    }

    /**
     * Merged code -> unicode map from every embedded ToUnicode CMap.
     * Keys are uppercase hex codes (usually 4 chars / 2 bytes).
     *
     * @param  string[]  $decodedStreams
     * @return array<string, string>
     */
    private static function toUnicodeMap(array $decodedStreams): array
    {
        $map = [];
        foreach ($decodedStreams as $content) {
            if (! str_contains($content, 'beginbf')) {
                continue;
            }
            // Parse bfchar and bfrange sections separately: a flat pair
            // scan would read across bfchar entries as false ranges.
            if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $content, $sections)) {
                foreach ($sections[1] as $section) {
                    if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $section, $pairs, PREG_SET_ORDER)) {
                        foreach ($pairs as $pair) {
                            $map[strtoupper($pair[1])] = self::utf16HexToUtf8($pair[2]);
                        }
                    }
                }
            }
            if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $content, $sections)) {
                foreach ($sections[1] as $section) {
                    if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $section, $ranges, PREG_SET_ORDER)) {
                        foreach ($ranges as $range) {
                            $from = hexdec($range[1]);
                            $to = hexdec($range[2]);
                            $target = hexdec($range[3]);
                            if ($to - $from > 4096 || $to < $from) {
                                continue;
                            }
                            $width = strlen($range[1]);
                            for ($code = $from; $code <= $to; $code++) {
                                $map[strtoupper(str_pad(dechex($code), $width, '0', STR_PAD_LEFT))]
                                    = mb_chr($target + ($code - $from), 'UTF-8') ?: '';
                            }
                        }
                    }
                    if (preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*\[([^\]]*)\]/', $section, $arrays, PREG_SET_ORDER)) {
                        foreach ($arrays as $array) {
                            $from = hexdec($array[1]);
                            $width = strlen($array[1]);
                            preg_match_all('/<([0-9A-Fa-f]+)>/', $array[3], $targets);
                            foreach ($targets[1] ?? [] as $index => $targetHex) {
                                $map[strtoupper(str_pad(dechex($from + $index), $width, '0', STR_PAD_LEFT))]
                                    = self::utf16HexToUtf8($targetHex);
                            }
                        }
                    }
                }
            }
        }

        return $map;
    }

    private static function utf16HexToUtf8(string $hex): string
    {
        if (strlen($hex) % 2 === 1) {
            $hex = '0'.$hex;
        }
        $bytes = hex2bin($hex) ?: '';
        if (strlen($bytes) >= 2 && strlen($bytes) % 2 === 0) {
            return mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
        }

        return self::toUtf8($bytes);
    }

    /** @param array<string,string> $toUnicode */
    private static function textFromContentStream(string $content, array $toUnicode): string
    {
        $out = [];
        $pattern = '/\((?:\\\\.|[^\\\\()])*\)\s*(?:Tj|\'|")'
            .'|<([0-9A-Fa-f\s]+)>\s*(?:Tj|\'|")'
            .'|\[(.*?)\]\s*TJ/s';
        if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $token = $match[0];
                if (($match[2] ?? '') !== '' && str_ends_with(trim($token), 'TJ')) {
                    $parts = [];
                    if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)|<([0-9A-Fa-f\s]+)>/', $match[2], $inner, PREG_SET_ORDER)) {
                        foreach ($inner as $piece) {
                            $parts[] = str_starts_with($piece[0], '(')
                                ? self::decodeLiteral(substr($piece[0], 1, -1))
                                : self::decodeHex($piece[1] ?? '', $toUnicode);
                        }
                    }
                    $out[] = implode('', $parts);
                } elseif (str_starts_with($token, '(')) {
                    $literal = preg_replace('/\s*(?:Tj|\'|")$/', '', $token) ?? $token;
                    $out[] = self::decodeLiteral(substr(trim($literal), 1, -1));
                } elseif (($match[1] ?? '') !== '') {
                    $out[] = self::decodeHex($match[1], $toUnicode);
                }
            }
        }
        $text = implode(' ', array_filter($out, fn ($part) => trim($part) !== ''));

        return trim($text);
    }

    private static function decodeLiteral(string $literal): string
    {
        $decoded = preg_replace_callback('/\\\\([nrtbf()\\\\]|[0-7]{1,3})/', function (array $m) {
            return match ($m[1]) {
                'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\b", 'f' => "\f",
                '(', ')', '\\' => $m[1],
                default => chr(octdec($m[1])),
            };
        }, $literal) ?? $literal;

        return self::toUtf8($decoded);
    }

    /** @param array<string,string> $toUnicode */
    private static function decodeHex(string $hex, array $toUnicode): string
    {
        $hex = strtoupper(preg_replace('/\s+/', '', $hex) ?? '');
        if ($hex === '') {
            return '';
        }
        if ($toUnicode !== []) {
            // Longest code width present in the map wins.
            $widths = array_unique(array_map('strlen', array_keys($toUnicode)));
            rsort($widths);
            foreach ($widths as $width) {
                if ($width > 0 && strlen($hex) % $width === 0) {
                    $out = '';
                    $hits = 0;
                    foreach (str_split($hex, $width) as $code) {
                        if (isset($toUnicode[$code])) {
                            $out .= $toUnicode[$code];
                            $hits++;
                        }
                    }
                    if ($hits > 0 && $hits >= intdiv(strlen($hex), $width) / 2) {
                        return $out;
                    }
                }
            }
        }
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }
        $bytes = hex2bin($hex) ?: '';
        // UTF-16BE without BOM: every second byte is zero for Latin text.
        if (strlen($bytes) >= 4 && strlen($bytes) % 2 === 0) {
            $zeros = 0;
            for ($i = 0; $i < strlen($bytes); $i += 2) {
                if ($bytes[$i] === "\0") {
                    $zeros++;
                }
            }
            if ($zeros >= intdiv(strlen($bytes), 2) * 0.6) {
                return mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
            }
        }

        return self::toUtf8($bytes);
    }

    private static function toUtf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }

        // Legacy single-byte encodings on Hungarian bills are usually
        // Windows-1250 / ISO-8859-2. Note: 'CP1250' and 'Windows-1250'
        // are not valid mbstring encoding names in every PHP build and
        // throw ValueError there, so go through iconv when available
        // and fall back to ISO-8859-2 (correct for Hungarian ő/ű).
        if (function_exists('iconv')) {
            $converted = @iconv('WINDOWS-1250', 'UTF-8//IGNORE', $bytes);
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }

        return mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-2');
    }
}
