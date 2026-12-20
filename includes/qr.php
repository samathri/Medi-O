<?php
/** QR generation via endroid/qr-code (already in vendor/). */

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel\ErrorCorrectionLevelHigh;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * Returns a data: URI image for embedding directly in <img src>.
 * PNG needs PHP's GD extension; servers without it get an SVG instead.
 * A page must never crash because its QR could not be drawn, so the last
 * resort is a small "QR unavailable" placeholder and a line in the error log.
 */
function qr_data_uri(string $payload, int $size = 260): string
{
    $writers = [];
    if (extension_loaded('gd')) $writers[] = PngWriter::class;
    $writers[] = SvgWriter::class;

    foreach ($writers as $writer) {
        try {
            return Builder::create()
                ->writer(new $writer())
                ->data($payload)
                ->encoding(new Encoding('UTF-8'))
                ->errorCorrectionLevel(new ErrorCorrectionLevelHigh())
                ->size($size)
                ->margin(12)
                ->build()
                ->getDataUri();
        } catch (\Throwable $e) {
            error_log('QR ' . basename(str_replace('\\', '/', $writer)) . ' failed: ' . $e->getMessage()
                . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    }

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 100 100">'
         . '<rect width="100" height="100" fill="#fff"/><text x="50" y="52" font-size="7" text-anchor="middle" fill="#555" '
         . 'font-family="sans-serif">QR unavailable</text></svg>';
    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}
