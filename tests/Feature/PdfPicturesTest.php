<?php

namespace Tests\Feature;

use App\Support\PdfImage;
use App\Support\PdfTheme;
use Tests\TestCase;

class PdfPicturesTest extends TestCase
{
    public function test_photos_are_turned_the_way_the_phone_noted(): void
    {
        $image = imagecreatetruecolor(40, 20);
        imagefilledrectangle($image, 0, 0, 40, 20, (int) imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        // Orientation 6: the phone was held upright.
        $tiff = "II*\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, 6, 0).pack('V', 0);
        $exif = "Exif\0\0".$tiff;
        $jpeg = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

        $uri = PdfImage::dataUri($jpeg, 'image/jpeg', 640);
        [$width, $height] = (array) getimagesizefromstring((string) base64_decode(substr($uri, strlen('data:image/jpeg;base64,'))));

        $this->assertSame([20, 40], [$width, $height]);
    }

    public function test_files_that_are_no_picture_stay_as_they_are(): void
    {
        $this->assertSame('data:image/heic;base64,'.base64_encode('kein Bild'), PdfImage::dataUri('kein Bild', 'image/heic', 640));
    }

    public function test_emojis_without_a_glyph_are_left_out(): void
    {
        $this->assertSame('<h1>Abos</h1>', PdfTheme::withoutEmojis('<h1>📄 Abos</h1>'));
        $this->assertSame('Vertrag.pdf', PdfTheme::withoutEmojis('&#128206; Vertrag.pdf'));
        $this->assertSame('Familie', PdfTheme::withoutEmojis('👨‍👩‍👧 Familie'));
        $this->assertSame('✓ ★ 5 € &#9654; łódź', PdfTheme::withoutEmojis('✓ ★ 5 € &#9654; łódź'));
    }
}
