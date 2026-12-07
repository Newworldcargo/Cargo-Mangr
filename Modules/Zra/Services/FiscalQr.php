<?php

namespace Modules\Zra\Services;

/** Local QR encoding: no third-party image requests or tracking. */
final class FiscalQr
{
    public function png(string $url): string
    {
        $matrix = (new \Milon\Barcode\QRcode($url, 'H'))->getBarcodeArray();
        $scale = 6;
        $quiet = 4;
        $image = imagecreatetruecolor(($matrix['num_cols'] + 2*$quiet)*$scale, ($matrix['num_rows'] + 2*$quiet)*$scale);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        $black = imagecolorallocate($image, 0, 0, 0);
        foreach ($matrix['bcode'] as $row=>$cells) {
            foreach ($cells as $column=>$filled) {
                if (!$filled) continue;
                $x = ($column + $quiet)*$scale;
                $y = ($row + $quiet)*$scale;
                imagefilledrectangle($image, $x, $y, $x+$scale-1, $y+$scale-1, $black);
            }
        }
        ob_start();
        try { imagepng($image); return base64_encode(ob_get_contents()); }
        finally { ob_end_clean(); imagedestroy($image); }
    }
}
