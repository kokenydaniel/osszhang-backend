<?php

namespace Tests\Unit;

use App\Support\PdfImageExtractor;
use App\Support\PdfTextExtractor;
use PHPUnit\Framework\TestCase;

class PdfExtractionTest extends TestCase
{
    private function pdf(array $objects): string
    {
        $out = "%PDF-1.4\n";
        foreach ($objects as $i => $body) {
            $out .= ($i + 1)." 0 obj\n{$body}\nendobj\n";
        }

        return $out."trailer\n<< /Root 1 0 R >>\n%%EOF";
    }

    private function streamObj(string $dict, string $data): string
    {
        return '<< /Length '.strlen($data)." {$dict} >>\nstream\n{$data}\nendstream";
    }

    public function test_legacy_single_byte_hungarian_text_does_not_throw(): void
    {
        // Regression: 'CP1250' is not a valid mbstring encoding name in
        // every PHP build and threw ValueError on real provider PDFs.
        $text = mb_convert_encoding(
            'Gázszámla fizetendő 21000 Ft ő ű határidő 2026-12-15',
            'ISO-8859-2',
            'UTF-8',
        );
        $pdf = $this->pdf([$this->streamObj('/Filter /FlateDecode', gzcompress("BT ({$text}) Tj ET"))]);

        $this->assertStringContainsString('Gázszámla', PdfTextExtractor::extract($pdf));
        $this->assertStringContainsString('ő ű', PdfTextExtractor::extract($pdf));
    }

    public function test_utf8_and_ascii85_filter_chain(): void
    {
        $utf8 = $this->pdf([$this->streamObj('', 'BT (Villanyszámla fizetendő 12345 Ft) Tj ET')]);
        $this->assertStringContainsString('Villanyszámla', PdfTextExtractor::extract($utf8));

        $raw = gzcompress('BT (Vízszámla fizetendő 9999 Ft csatorna) Tj ET');
        $a85 = '';
        foreach (str_split($raw, 4) as $chunk) {
            $num = unpack('N', str_pad($chunk, 4, "\0"))[1];
            $enc = '';
            for ($i = 0; $i < 5; $i++) {
                $enc = chr(33 + ($num % 85)).$enc;
                $num = intdiv($num, 85);
            }
            $a85 .= $enc;
        }
        $chained = $this->pdf([$this->streamObj('/Filter [/ASCII85Decode /FlateDecode]', $a85.'~>')]);
        $this->assertStringContainsString('Vízszámla', PdfTextExtractor::extract($chained));
    }

    public function test_subset_font_tounicode_hex_text(): void
    {
        $cmap = '/CIDInit /ProcSet findresource begin 12 dict begin begincmap '
            .'1 begincodespacerange <0000> <FFFF> endcodespacerange '
            .'3 beginbfchar <0001> <0047> <0002> <00E1> <0003> <007A> endbfchar '
            .'1 beginbfrange <0010> <0012> <0061> endbfrange endcmap end end';
        $pdf = $this->pdf([
            $this->streamObj('/Filter /FlateDecode', gzcompress($cmap)),
            $this->streamObj('/Filter /FlateDecode', gzcompress('BT <000100020003001000110012> Tj ET')),
        ]);

        $this->assertSame('Gázabc', PdfTextExtractor::extract($pdf));
    }

    public function test_multipage_text(): void
    {
        $pdf = $this->pdf([
            $this->streamObj('/Filter /FlateDecode', gzcompress('BT (Első oldal számla összege) Tj ET')),
            $this->streamObj('/Filter /FlateDecode', gzcompress('BT (Második oldal fizetendő összeg) Tj ET')),
        ]);
        $text = PdfTextExtractor::extract($pdf);
        $this->assertStringContainsString('Első oldal', $text);
        $this->assertStringContainsString('Második oldal', $text);
    }

    public function test_scanned_jpeg_and_flate_rgb_images(): void
    {
        $img = imagecreatetruecolor(200, 100);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        ob_start();
        imagejpeg($img, null, 85);
        $jpeg = ob_get_clean();
        imagedestroy($img);

        $scanned = $this->pdf([$this->streamObj(
            '/Type /XObject /Subtype /Image /Width 200 /Height 100 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode',
            $jpeg,
        )]);
        $this->assertSame('', PdfTextExtractor::extract($scanned));
        $got = PdfImageExtractor::largestImage($scanned);
        $this->assertNotNull($got);
        $this->assertStringStartsWith("\xFF\xD8", $got['bytes']);

        $pixels = str_repeat("\xFF\x00\x00", 100);
        $flate = $this->pdf([$this->streamObj(
            '/Type /XObject /Subtype /Image /Width 10 /Height 10 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode',
            gzcompress($pixels),
        )]);
        $this->assertNotNull(PdfImageExtractor::largestImage($flate));
    }

    public function test_encrypted_flag(): void
    {
        $this->assertTrue(PdfTextExtractor::isEncrypted("%PDF-1.4\ntrailer\n<< /Encrypt 5 0 R >>"));
        $this->assertFalse(PdfTextExtractor::isEncrypted("%PDF-1.4\ntrailer\n<< /Root 1 0 R >>"));
    }
}
