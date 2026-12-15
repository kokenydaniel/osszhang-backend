<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;

/**
 * Virus-scan pipeline for uploaded files.
 *
 * Statuses: pending_scan (new upload, not yet checked),
 * clean, rejected (infected; download blocked),
 * legacy_unscanned (uploaded before scanning existed).
 *
 * If a clamd is configured (CLAMAV_HOST), the file is scanned
 * synchronously at upload time over the INSTREAM protocol. Without a
 * configured scanner — or if it is unreachable — the file honestly
 * stays pending_scan; it is never marked clean without a real scan.
 */
class FileScanService
{
    public const STATUS_PENDING = 'pending_scan';

    public const STATUS_CLEAN = 'clean';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_LEGACY = 'legacy_unscanned';

    public function isConfigured(): bool
    {
        return trim((string) config('filescan.clamav_host')) !== '';
    }

    /** Scan an uploaded file; returns the scan_status to store. */
    public function scanUploadedFile(UploadedFile $file): string
    {
        $path = $file->getRealPath();
        if ($path === false || $path === '') {
            return self::STATUS_PENDING;
        }
        $contents = @file_get_contents($path);

        return $contents === false ? self::STATUS_PENDING : $this->scanContents($contents);
    }

    /** Scan raw contents (server-generated/imported documents). */
    public function scanContents(string $contents): string
    {
        if (! $this->isConfigured() || $contents === '') {
            return self::STATUS_PENDING;
        }

        $response = $this->clamdInstream($contents);
        if ($response === null) {
            // Scanner unreachable/erroring: stay honestly pending.
            return self::STATUS_PENDING;
        }

        return self::statusFromClamdResponse($response);
    }

    public static function statusFromClamdResponse(string $response): string
    {
        $response = trim($response);
        if (str_contains($response, 'FOUND')) {
            return self::STATUS_REJECTED;
        }
        if (str_ends_with($response, 'OK')) {
            return self::STATUS_CLEAN;
        }

        return self::STATUS_PENDING;
    }

    /** Block downloads of files the scanner rejected. */
    public static function assertDownloadable(?string $scanStatus): void
    {
        abort_if(
            $scanStatus === self::STATUS_REJECTED,
            403,
            'Ezt a fájlt a vírusellenőrzés elutasította, ezért nem tölthető le.',
        );
    }

    private function clamdInstream(string $contents): ?string
    {
        $host = trim((string) config('filescan.clamav_host'));
        $port = (int) config('filescan.clamav_port', 3310);
        $timeout = (float) config('filescan.clamav_timeout_seconds', 10);

        $socket = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if ($socket === false) {
            return null;
        }

        try {
            stream_set_timeout($socket, (int) ceil($timeout));
            fwrite($socket, "zINSTREAM\0");
            foreach (str_split($contents, 8192) as $chunk) {
                fwrite($socket, pack('N', strlen($chunk)).$chunk);
            }
            fwrite($socket, pack('N', 0));

            $response = '';
            while (! feof($socket)) {
                $part = fread($socket, 4096);
                if ($part === false || $part === '') {
                    break;
                }
                $response .= $part;
            }

            return $response !== '' ? $response : null;
        } catch (\Throwable) {
            return null;
        } finally {
            fclose($socket);
        }
    }
}
