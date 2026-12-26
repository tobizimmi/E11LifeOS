<?php

namespace App\Support;

use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Pictures for PDFs. Phones store photos lying down and note the rotation in the file; dompdf ignores
 * that note, so the photo is turned here. It also gets no larger than needed, which keeps the PDF small.
 */
class PdfImage
{
    /**
     * @param  int  $side  longest side in pixels
     */
    public static function dataUri(string $binary, string $mime, int $side): string
    {
        try {
            return 'data:image/jpeg;base64,'.base64_encode((string) (new ImageManager(new Driver))->read($binary)->scaleDown($side, $side)->toJpeg(82));
        } catch (Throwable) {
            // Not readable for GD: the PDF gets the file as it is.
            return 'data:'.$mime.';base64,'.base64_encode($binary);
        }
    }
}
