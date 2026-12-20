<?php

namespace App\Support;

/**
 * Extracts the largest embedded page image from a scanned/image PDF so
 * it can go through the same AI image reading as a photographed bill.
 * Supports DCTDecode (JPEG, passed through) and FlateDecode raw pixels
 * (DeviceRGB/DeviceGray/DeviceCMYK, optional PNG predictor) re-encoded
 * as JPEG with GD. Bounded size; nothing is executed.
 */
final class PdfImageExtractor
{
    private const MAX_PIXELS = 40_000_000;

    /** @return array{bytes:string, mime:string}|null */
    public static function largestImage(string $pdfBytes): ?array
    {
        if (! str_starts_with($pdfBytes, '%PDF-')) {
            return null;
        }
        $best = null;
        $bestArea = 0;
        foreach (PdfTextExtractor::streams($pdfBytes) as $stream) {
            $dict = $stream['dictionary'];
            if (! preg_match('/\/Subtype\s*\/Image/', $dict)) {
                continue;
            }
            $width = self::intValue($dict, 'Width');
            $height = self::intValue($dict, 'Height');
            if ($width <= 0 || $height <= 0 || $width * $height > self::MAX_PIXELS) {
                continue;
            }
            $area = $width * $height;
            if ($area <= $bestArea) {
                continue;
            }
            $image = self::decodeImage($dict, $stream['raw'], $width, $height);
            if ($image !== null) {
                $best = $image;
                $bestArea = $area;
            }
        }

        return $best;
    }

    private static function intValue(string $dict, string $key): int
    {
        return preg_match('/\/'.$key.'\s+(\d+)/', $dict, $m) ? (int) $m[1] : 0;
    }

    /** @return array{bytes:string, mime:string}|null */
    private static function decodeImage(string $dict, string $raw, int $width, int $height): ?array
    {
        $filters = PdfTextExtractor::filters($dict);
        if (in_array('DCTDecode', $filters, true) || in_array('DCT', $filters, true)) {
            $jpeg = trim($raw);
            if (str_starts_with($jpeg, "\xFF\xD8")) {
                return ['bytes' => $jpeg, 'mime' => 'image/jpeg'];
            }

            return null;
        }
        if (! extension_loaded('gd')) {
            return null;
        }
        $data = PdfTextExtractor::decodeStream($dict, $raw);
        if ($data === null) {
            return null;
        }
        $components = match (true) {
            str_contains($dict, 'DeviceRGB') => 3,
            str_contains($dict, 'DeviceCMYK') => 4,
            str_contains($dict, 'DeviceGray') => 1,
            default => 3,
        };
        $bits = self::intValue($dict, 'BitsPerComponent') ?: 8;
        if ($bits !== 8) {
            return null;
        }
        $predictor = self::intValue($dict, 'Predictor');
        $rowBytes = $width * $components;
        if ($predictor >= 10) {
            $data = self::unpredictPng($data, $rowBytes, $components, $height);
            if ($data === null) {
                return null;
            }
        }
        if (strlen($data) < $rowBytes * $height) {
            return null;
        }
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            return null;
        }
        for ($y = 0; $y < $height; $y++) {
            $row = $y * $rowBytes;
            for ($x = 0; $x < $width; $x++) {
                $i = $row + $x * $components;
                if ($components === 1) {
                    $v = ord($data[$i]);
                    $color = imagecolorallocate($image, $v, $v, $v);
                } elseif ($components === 4) {
                    $c = ord($data[$i]) / 255;
                    $m = ord($data[$i + 1]) / 255;
                    $yy = ord($data[$i + 2]) / 255;
                    $k = ord($data[$i + 3]) / 255;
                    $color = imagecolorallocate(
                        $image,
                        (int) (255 * (1 - $c) * (1 - $k)),
                        (int) (255 * (1 - $m) * (1 - $k)),
                        (int) (255 * (1 - $yy) * (1 - $k)),
                    );
                } else {
                    $color = imagecolorallocate($image, ord($data[$i]), ord($data[$i + 1]), ord($data[$i + 2]));
                }
                imagesetpixel($image, $x, $y, $color);
            }
        }
        ob_start();
        imagejpeg($image, null, 85);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return is_string($bytes) && $bytes !== ''
            ? ['bytes' => $bytes, 'mime' => 'image/jpeg']
            : null;
    }

    private static function unpredictPng(string $data, int $rowBytes, int $bpp, int $height): ?string
    {
        $stride = $rowBytes + 1;
        if (strlen($data) < $stride * $height) {
            return null;
        }
        $out = '';
        $prev = str_repeat("\0", $rowBytes);
        for ($y = 0; $y < $height; $y++) {
            $filter = ord($data[$y * $stride]);
            $row = substr($data, $y * $stride + 1, $rowBytes);
            $recon = '';
            for ($i = 0; $i < $rowBytes; $i++) {
                $a = $i >= $bpp ? ord($recon[$i - $bpp]) : 0;
                $b = ord($prev[$i]);
                $c = $i >= $bpp ? ord($prev[$i - $bpp]) : 0;
                $value = ord($row[$i]);
                $recon .= chr(match ($filter) {
                    0 => $value,
                    1 => ($value + $a) & 0xFF,
                    2 => ($value + $b) & 0xFF,
                    3 => ($value + intdiv($a + $b, 2)) & 0xFF,
                    4 => ($value + self::paeth($a, $b, $c)) & 0xFF,
                    default => $value,
                });
            }
            $out .= $recon;
            $prev = $recon;
        }

        return $out;
    }

    private static function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }
}
