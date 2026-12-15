<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Content-based upload validation.
 *
 * The client-supplied filename/extension is never trusted on its own:
 * the real content type is sniffed from the bytes (finfo), the magic
 * bytes must match the claimed family, and the extension must belong
 * to that same family. A script renamed to ".pdf" or a PNG named
 * ".jpg" is rejected. Size and emptiness are checked too.
 */
final class UploadContentValidator
{
    /** extension => [allowed sniffed mime types, magic check name] */
    private const FAMILIES = [
        'pdf' => [['application/pdf'], 'pdf'],
        'jpg' => [['image/jpeg'], 'jpeg'],
        'jpeg' => [['image/jpeg'], 'jpeg'],
        'png' => [['image/png'], 'png'],
        'webp' => [['image/webp'], 'webp'],
        'gif' => [['image/gif'], 'gif'],
        'xls' => [['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream'], 'ole'],
        'xlsx' => [['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'], 'zip'],
        'csv' => [['text/csv', 'text/plain', 'application/csv'], 'text'],
    ];

    /**
     * @param  string[]  $extensions  allowlist for this endpoint
     *
     * @throws ValidationException
     */
    public static function validate(?UploadedFile $file, int $maxKb, array $extensions, string $field = 'file'): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([$field => [$message]]);

        if ($file === null || ! $file->isValid()) {
            $fail('Fájl feltöltése kötelező.');
        }

        $size = $file->getSize();
        if ($size === false || $size <= 0) {
            $fail('A feltöltött fájl üres.');
        }
        if ($size > $maxKb * 1024) {
            $fail('A fájl túl nagy (legfeljebb '.round($maxKb / 1024, 1).' MB lehet).');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $extensions = array_map('strtolower', $extensions);
        if ($extension === '' || ! in_array($extension, $extensions, true) || ! isset(self::FAMILIES[$extension])) {
            $fail('Ez a fájltípus nem tölthető fel. Engedélyezett: '.implode(', ', $extensions).'.');
        }

        [$allowedMimes, $magic] = self::FAMILIES[$extension];

        // Sniffed from the actual bytes, not the client headers.
        $sniffedMime = strtolower((string) $file->getMimeType());
        if (! in_array($sniffedMime, array_map('strtolower', $allowedMimes), true)) {
            $fail('A fájl tartalma nem felel meg a kiterjesztésének.');
        }

        $head = self::readHead($file);
        if (! self::magicMatches($magic, $head)) {
            $fail('A fájl tartalma nem felel meg a kiterjesztésének.');
        }
    }

    private static function readHead(UploadedFile $file): string
    {
        $path = $file->getRealPath();
        if ($path === false || $path === '') {
            return '';
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }
        $head = (string) fread($handle, 8192);
        fclose($handle);

        return $head;
    }

    private static function magicMatches(string $magic, string $head): bool
    {
        return match ($magic) {
            'pdf' => str_starts_with($head, '%PDF-'),
            'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1a\n"),
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'gif' => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            'ole' => str_starts_with($head, "\xD0\xCF\x11\xE0"),
            'zip' => str_starts_with($head, "PK\x03\x04"),
            // Plain text: no NUL bytes in the head.
            'text' => $head !== '' && ! str_contains($head, "\0"),
            default => false,
        };
    }
}
