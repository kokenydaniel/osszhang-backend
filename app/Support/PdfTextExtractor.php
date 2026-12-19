<?php

namespace App\Support;

/**
 * Minimal, safe text extraction for text-based PDFs (utility bills
 * downloaded from a provider portal are normally text PDFs).
 *
 * Only FlateDecode content streams are inflated (bounded output) and
 * only Tj/TJ text-showing operators are read. Nothing is executed, no
 * external tool is invoked, and embedded actions/JavaScript are
 * ignored. Scanned/image-only PDFs yield little or no text; callers
 * must then say so honestly instead of pretending extraction worked.
 */
final class PdfTextExtractor
{
    private const MAX_STREAMS = 64;

    private const MAX_INFLATED_BYTES = 2 * 1024 * 1024;

    private const MAX_TEXT_CHARS = 20000;

    public static function extract(string $pdfBytes): string
    {
        if (! str_starts_with($pdfBytes, '%PDF-')) {
            return '';
        }

        $texts = [];
        $offset = 0;
        $streams = 0;
        while ($streams < self::MAX_STREAMS
            && ($start = strpos($pdfBytes, 'stream', $offset)) !== false) {
            $dataStart = $start + strlen('stream');
            // Stream data starts after CRLF or LF.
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
            $offset = $end + strlen('endstream');
            $streams++;

            $dictionary = substr($pdfBytes, max(0, $start - 1024), min(1024, $start));
            $content = null;
            if (str_contains($dictionary, 'FlateDecode')) {
                $inflated = @gzuncompress(trim($raw), self::MAX_INFLATED_BYTES);
                if ($inflated === false) {
                    $inflated = @gzinflate(trim($raw), self::MAX_INFLATED_BYTES);
                }
                $content = $inflated === false ? null : $inflated;
            } elseif (str_contains($raw, ' Tj') || str_contains($raw, ' TJ')) {
                $content = $raw;
            }
            if ($content === null || $content === '') {
                continue;
            }

            $text = self::textFromContentStream($content);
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

    private static function textFromContentStream(string $content): string
    {
        $out = [];
        // (literal) Tj  and  [(a) 10 (b)] TJ  and  <hex> Tj
        if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)\s*Tj|<([0-9A-Fa-f\s]+)>\s*Tj|\[(.*?)\]\s*TJ/s', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $token = $match[0];
                if (str_ends_with(trim($token), 'TJ') && ($match[2] ?? '') !== '') {
                    $parts = [];
                    if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)|<([0-9A-Fa-f\s]+)>/', $match[2], $inner, PREG_SET_ORDER)) {
                        foreach ($inner as $piece) {
                            $parts[] = str_starts_with($piece[0], '(')
                                ? self::decodeLiteral(substr($piece[0], 1, -1))
                                : self::decodeHex($piece[1] ?? '');
                        }
                    }
                    $out[] = implode('', $parts);
                } elseif (str_starts_with($token, '(')) {
                    $literal = preg_replace('/\s*Tj$/', '', $token) ?? $token;
                    $out[] = self::decodeLiteral(substr(trim($literal), 1, -1));
                } elseif (($match[1] ?? '') !== '') {
                    $out[] = self::decodeHex($match[1]);
                }
            }
        }
        // Line moves become line breaks for readability.
        $text = implode(' ', array_filter($out, fn ($part) => $part !== ''));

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

    private static function decodeHex(string $hex): string
    {
        $hex = preg_replace('/\s+/', '', $hex) ?? '';
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }
        $bytes = $hex === '' ? '' : (hex2bin($hex) ?: '');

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
        // Windows-1250 / ISO-8859-2.
        return mb_convert_encoding($bytes, 'UTF-8', 'Windows-1250');
    }
}
