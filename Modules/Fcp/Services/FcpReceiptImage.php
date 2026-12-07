<?php

namespace Modules\Fcp\Services;

use GdImage;
use Illuminate\Support\Carbon;
use NumberFormatter;

final class FcpReceiptImage
{
    private const WIDTH = 1080;
    private const MARGIN = 48;
    private const VALUE_X = 353;
    private const VALUE_WIDTH = 660;
    private const LINE = 33;

    public function __construct(private FcpLedger $ledger) {}

    public function usesTodayCargoLogo(object $record): bool
    {
        return $record->route === 'China';
    }

    public function logoAsset(object $record): string
    {
        return $this->usesTodayCargoLogo($record)
            ? 'assets/lte/today-cargo-fcp-logo.png'
            : 'assets/lte/cargo-logo-email.png';
    }

    public function render(object $record, ?object $branch): string
    {
        if ($record->status !== 'paid' || !$record->received_at) {
            return $this->renderSummary($record, $branch);
        }

        $fontDirectory = base_path('vendor/dompdf/dompdf/lib/fonts');
        $regular = $fontDirectory.'/DejaVuSans.ttf';
        $bold = $fontDirectory.'/DejaVuSans-Bold.ttf';
        $date = Carbon::parse($record->received_at)->format('d M Y, H:i');

        $rows = [
            'FCP reference' => [FcpLedger::transactionReference($record)],
            'Date' => [$date],
            'Branch' => [$branch->name ?? '—'],
        ];
        if (!empty($branch->country_name)) $rows['Country'] = [$branch->country_name];
        $rows += [
            'Payment sender' => [$record->client_name],
            'Supplier' => [$record->supplier_name],
            'Payment route' => [$record->route],
        ];
        if ($record->payment_reference) $rows['Payment reference'] = [$record->payment_reference];

        $format = new NumberFormatter('en', NumberFormatter::SPELLOUT);
        $amounts = $this->ledger->receiptAmountsInUsd($record);
        $customerTotal = $record->funded_at ? 'Amount collected' : 'Customer total';
        $payout = 'Supplier payout';
        $rows[$customerTotal] = [
            $this->formatUsd($amounts['total_funds']),
            $this->usdInWords($format, $amounts['total_funds']),
        ];
        $rows['Handling fee'] = [$this->formatUsd($amounts['handling_fee'])];
        $rows[$payout] = [
            $this->formatUsd($amounts['supplier_amount']),
            $this->usdInWords($format, $amounts['supplier_amount']),
        ];
        $layout = [];
        $height = 232;
        foreach ($rows as $label => $values) {
            $labelLines = $this->wrap($label, $bold, 17, self::VALUE_X - self::MARGIN - 40);
            $valueLines = [];
            foreach ($values as $index => $value) {
                $font = count($values) > 1 && $index === 0 ? $bold : $regular;
                $font = $this->fontFor($value, $font);
                $size = $index === 0 ? 20 : 15;
                foreach ($this->wrap($value, $font, $size, self::VALUE_WIDTH) as $line) {
                    $valueLines[] = [$line, $font, $size];
                }
            }
            $rowHeight = max(count($labelLines), count($valueLines)) * self::LINE + 26;
            $layout[] = [$labelLines, $valueLines, $rowHeight, count($values) > 1];
            $height += $rowHeight;
        }

        $canvas = imagecreatetruecolor(self::WIDTH, $height + 78);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        $navy = imagecolorallocate($canvas, 1, 38, 66);
        $muted = imagecolorallocate($canvas, 71, 92, 111);
        $lineColor = imagecolorallocate($canvas, 213, 225, 235);
        $accent = imagecolorallocate($canvas, 244, 196, 32);
        $highlight = imagecolorallocate($canvas, 237, 243, 248);
        $statusColor = imagecolorallocate($canvas, 22, 99, 70);
        imagefill($canvas, 0, 0, $white);
        $logo = imagecreatefrompng(public_path($this->logoAsset($record)));
        imagefilledrectangle($canvas, 0, 0, self::WIDTH - 1, 8, $accent);
        $this->drawLogo($canvas, $logo, self::MARGIN, 24, 200, 86);
        $this->text($canvas, 'Supplier payment receipt', $bold, 30, self::MARGIN, 155, $navy);
        $this->text($canvas, 'Supplier receipt confirmed', $bold, 18, self::MARGIN, 195, $statusColor);

        $y = 232;
        foreach ($layout as [$labels, $values, $rowHeight, $emphasized]) {
            if ($emphasized) imagefilledrectangle($canvas, self::MARGIN, $y, self::WIDTH - self::MARGIN, $y + $rowHeight, $highlight);
            imagerectangle($canvas, self::MARGIN, $y, self::WIDTH - self::MARGIN, $y + $rowHeight, $lineColor);
            imageline($canvas, self::VALUE_X - 20, $y, self::VALUE_X - 20, $y + $rowHeight, $lineColor);
            foreach ($labels as $index => $label) {
                $this->text($canvas, $label, $bold, 17, self::MARGIN + 18, $y + 39 + self::LINE * $index, $muted);
            }
            foreach ($values as $index => [$value, $font, $size]) {
                $this->text($canvas, $value, $font, $size, self::VALUE_X, $y + 39 + self::LINE * $index, $index === 0 ? $navy : $muted);
            }
            $y += $rowHeight;
        }

        $this->text($canvas, 'NEW WORLD CARGO', $bold, 13, self::MARGIN, $y + 43, $muted);

        return $this->png($canvas);
    }

    private function renderSummary(object $record, ?object $branch): string
    {
        $canvas = imagecreatefrompng(__DIR__.'/../Resources/images/payment-summary-template.png');
        if (!$this->usesTodayCargoLogo($record)) {
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefilledrectangle($canvas, 0, 0, imagesx($canvas) - 1, 185, $white);
            $logo = imagecreatefrompng(public_path($this->logoAsset($record)));
            $this->drawLogo($canvas, $logo, 108, 25, 350, 135);
        }
        $black = imagecolorallocate($canvas, 0, 0, 0);
        $fontDirectory = '/usr/share/fonts/truetype/liberation';
        $regular = $fontDirectory.'/LiberationSans-Regular.ttf';
        $bold = $fontDirectory.'/LiberationSans-Bold.ttf';
        if (!is_readable($regular) || !is_readable($bold)) {
            $regular = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf');
            $bold = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        }

        $format = new NumberFormatter('en', NumberFormatter::SPELLOUT);
        $amounts = $this->ledger->receiptAmountsInUsd($record);
        $collected = $amounts['total_funds'];
        $payout = $amounts['supplier_amount'];
        $fields = [
            [$branch->country_name ?? '—', $regular, 16, 226],
            [Carbon::parse($record->created_at)->format('Y/m/d'), $regular, 16, 290],
            [FcpLedger::transactionReference($record), $regular, 16, 352],
            [$this->formatUsd($collected, ''), $regular, 19, 405],
            [ucwords($this->usdInWords($format, $collected)), $bold, 16, 436],
            [mb_strtoupper($record->client_name), $bold, 16, 496],
            [$this->formatUsd($payout, ''), $regular, 19, 553],
            [ucwords($this->usdInWords($format, $payout)), $bold, 16, 584],
        ];

        foreach ($fields as [$value, $font, $size, $baseline]) {
            $font = $this->fontFor($value, $font);
            while ($size > 1 && $this->width($value, $font, $size) > 790) {
                $size--;
            }
            $this->text($canvas, $value, $font, $size, 308, $baseline, $black);
        }

        return $this->png($canvas);
    }

    private function drawLogo(GdImage $canvas, GdImage $logo, int $x, int $y, int $maxWidth, int $maxHeight): void
    {
        $scale = min($maxWidth / imagesx($logo), $maxHeight / imagesy($logo));
        imagecopyresampled($canvas, $logo, $x, $y, 0, 0, (int) round(imagesx($logo) * $scale), (int) round(imagesy($logo) * $scale), imagesx($logo), imagesy($logo));
    }

    private function png(GdImage $canvas): string
    {
        ob_start();
        try {
            imagepng($canvas);
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function formatUsd(?string $amount, string $separator = ' '): string
    {
        return $amount === null ? 'USD rate unavailable' : 'USD'.$separator.number_format($amount, 2);
    }

    private function usdInWords(NumberFormatter $format, ?string $amount): string
    {
        if ($amount === null) return '';
        [$whole, $decimal] = array_pad(explode('.', $amount, 2), 2, '');
        $cents = str_pad($decimal, 2, '0');
        $words = $format->format((int) $whole);
        if ($cents !== '00') {
            $words .= ' point '.$format->format((int) $cents[0]).' '.$format->format((int) $cents[1]);
        }

        return ucfirst($words).' dollars';
    }

    private function fontFor(string $text, string $font): string
    {
        $cjk = '/usr/share/fonts/truetype/droid/DroidSansFallbackFull.ttf';
        return preg_match('/\p{Han}/u', $text) && is_readable($cjk) ? $cjk : $font;
    }

    private function wrap(string $text, string $font, int $size, int $width): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if ($line !== '' && $this->width($line.' '.$word, $font, $size) > $width) {
                $lines[] = $line;
                $line = '';
            }
            if ($this->width($word, $font, $size) <= $width) {
                $line = $line === '' ? $word : $line.' '.$word;
                continue;
            }
            foreach (mb_str_split($word) as $letter) {
                if ($this->width($line.$letter, $font, $size) > $width) {
                    $lines[] = $line;
                    $line = '';
                }
                $line .= $letter;
            }
        }
        $lines[] = $line;

        return $lines;
    }

    private function width(string $text, string $font, int $size): int
    {
        $box = imagettfbbox($size, 0, $font, $text);
        return $box[2] - $box[0];
    }

    private function text(GdImage $canvas, string $text, string $font, int $size, int $x, int $y, int $color): void
    {
        imagettftext($canvas, $size, 0, $x, $y, $color, $font, $text);
    }
}
