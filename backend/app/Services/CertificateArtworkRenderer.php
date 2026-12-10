<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use App\Support\CertificateText;
use App\Support\UnicodeText;
use Carbon\CarbonImmutable;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

/**
 * The approved editorial artwork, shared by authoring preview and issuance.
 * Pure rendering: it never queries learners, creates credentials or writes files.
 * Keep this version's assets and coordinates stable for artifact recovery.
 */
final class CertificateArtworkRenderer
{
    public const VERSION = 'editorial_v3';

    public const PAPER_ASSET = 'certificates/paper/paper.png';

    public const WIDTH = 2800;

    public const HEIGHT = 1900;

    private const SCALE = 2;

    private const INK = [16, 28, 45];

    private const SECONDARY = [102, 112, 123];

    private const PAPER = [252, 252, 250];

    /** @param array{url:string,title:string,hint:string,type:string} $destination */
    public function render(Certificate $certificate, array $destination): string
    {
        if ($certificate->certificate_design_version !== self::VERSION) {
            throw new \InvalidArgumentException('Unsupported certificate artwork version.');
        }
        foreach (['holder_name', 'course_name', 'certificate_text', 'public_id'] as $field) {
            if (UnicodeText::clean($certificate->{$field}, false) === '') {
                throw new \InvalidArgumentException('Incomplete certificate artwork snapshot.');
            }
        }
        if (! $certificate->generated_at instanceof \DateTimeInterface) {
            throw new \InvalidArgumentException('Missing certificate issue date.');
        }
        foreach (['type', 'url', 'title', 'hint'] as $field) {
            if (! isset($destination[$field]) || ! is_string($destination[$field]) || trim($destination[$field]) === '') {
                throw new \InvalidArgumentException('Incomplete certificate QR destination.');
            }
        }
        if (! in_array($destination['type'], ['certificate', 'portfolio'], true)
            || filter_var($destination['url'], FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException('Invalid certificate QR destination.');
        }

        $canvas = imagecreatefrompng(resource_path(self::PAPER_ASSET));
        if (! $canvas) {
            throw new \RuntimeException('Unable to create certificate canvas.');
        }
        try {
            $this->drawPaper($canvas, $certificate, $destination);

            ob_start();
            try {
                if (! imagepng($canvas, null, 6)) {
                    throw new \RuntimeException('Unable to encode certificate.');
                }

                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        } finally {
            imagedestroy($canvas);
        }
    }

    private function drawPaper(\GdImage $canvas, Certificate $certificate, array $destination): void
    {
        $claim = UnicodeText::clean($certificate->certificate_completion_text, false);
        $offset = $claim === '' ? 23 : 0;
        $this->text($canvas, 'تشهد رُكن أن', 700, 260 + $offset, 27, 'Medium', [82, 96, 108]);
        $this->text($canvas, $certificate->holder_name, 700, 355 + $offset, 111, 'Amiri', [16, 40, 62], 1084);
        $ruleY = (459 + $offset) * self::SCALE;
        imageline($canvas, 1346, $ruleY, 1454, $ruleY, imagecolorallocate($canvas, 113, 135, 158));

        // GD paints visual order from the left including when the course title is in English.
        $courseLine = CertificateText::shape($certificate->course_name).' '.CertificateText::shape($certificate->certificate_text);
        $claimY = 567;
        if ($this->fitsCourseLine($courseLine, 20)) {
            $this->text($canvas, $courseLine, 700, 513 + $offset, 41, 'Medium', [25, 54, 79], 1050, true);
        } else {
            // Leave the approved one-line layout intact for ordinary titles.
            // Shape each wrapped line separately so Arabic keeps its reading order.
            $y = 494;
            $this->text($canvas, $certificate->certificate_text, 700, $y, 24, 'Medium', [25, 54, 79], 1050);
            foreach ($this->courseTitleLines($certificate->course_name) as $line) {
                $y += 32;
                $this->text($canvas, $line, 700, $y, 24, 'Medium', [25, 54, 79], 1050, true);
            }
            $claimY = $y + 35;
        }
        if ($claim !== '') {
            $this->text($canvas, $claim, 700, $claimY, 25, 'Medium', [83, 98, 112], 1050);
        }

        $this->text($canvas, $this->visualDate($certificate->generated_at),
            1090, 781, 25, 'Medium', [23, 46, 72], 350, true);
        $title = $destination['title'];
        $labelWidth = $this->measure(CertificateText::shape($title), 24, 'Medium')['width'] / self::SCALE;
        $qrWidth = 120;
        $left = 310 - ($labelWidth + 8 + $qrWidth) / 2;
        $this->text($canvas, $title, $left + $labelWidth / 2, 757, 24, 'Medium', [23, 46, 72], 230);
        $this->qr($canvas, $destination['url'], (int) round($left + $labelWidth + 8 + $qrWidth / 2), 757, 196, 22);
        $this->identifier($canvas, $certificate->public_id, 877, 14);
    }

    private function fitsCourseLine(string $visualText, int $size): bool
    {
        return $this->measure($this->literalText($visualText), $size, 'Medium')['width'] <= 1050 * self::SCALE;
    }

    /** @return list<string> */
    private function courseTitleLines(string $title): array
    {
        $lines = [];
        $line = '';
        $words = preg_split('/\s+/u', UnicodeText::clean($title, false), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $word) {
            $next = $line === '' ? $word : $line.' '.$word;
            if ($this->fitsCourseLine(CertificateText::shape($next), 24)) {
                $line = $next;

                continue;
            }
            if ($line !== '') {
                $lines[] = CertificateText::shape($line);
            }
            $line = $word;
            if (! $this->fitsCourseLine(CertificateText::shape($word), 24)) {
                // A title can contain an unbroken token. Break at graphemes,
                // never between an Arabic letter and its combining marks.
                $line = '';
                preg_match_all('/\X/u', $word, $clusters);
                foreach ($clusters[0] as $cluster) {
                    if ($line !== '' && ! $this->fitsCourseLine(CertificateText::shape($line.$cluster), 24)) {
                        $lines[] = CertificateText::shape($line);
                        $line = '';
                    }
                    $line .= $cluster;
                }
            }
        }
        if ($line !== '') {
            $lines[] = CertificateText::shape($line);
        }

        return $lines;
    }

    private function identifier(\GdImage $canvas, string $id, int $y, int $identifierSize): void
    {
        // One centred identifier group, with the label to its right in RTL.
        $label = 'رقم الشهادة';
        $labelWidth = $this->measure(CertificateText::shape($label), $identifierSize, 'Regular')['width'] / self::SCALE;
        $idWidth = $this->measure($id, $identifierSize, 'Regular')['width'] / self::SCALE;
        $left = 700 - ($idWidth + 12 + $labelWidth) / 2;
        $this->text($canvas, $id, $left + $idWidth / 2, $y, $identifierSize, 'Regular', self::SECONDARY);
        $this->text($canvas, $label, $left + $idWidth + 12 + $labelWidth / 2, $y, $identifierSize, 'Regular', self::SECONDARY);
    }

    /** Draw around the real glyph bounds, not GD's inconsistent RTL alignment. */
    private function text(\GdImage $canvas, string $value, float $x, float $y, int $size,
        string $weight, array $color, int $maxWidth = 1176, bool $alreadyShaped = false): void
    {
        $text = $alreadyShaped ? $value : CertificateText::shape($value);
        // GD decodes numeric entities in both imagettfbbox and imagettftext.
        // Preserve the literal snapshot:
        // an authored "&#65;" must not silently become "A" on the credential.
        $text = $this->literalText($text);
        $bounds = $this->measure($text, $size, $weight);
        while ($bounds['width'] > $maxWidth * self::SCALE && $size > 10) {
            $bounds = $this->measure($text, --$size, $weight);
        }
        if ($bounds['width'] > $maxWidth * self::SCALE) {
            throw new \RuntimeException('Certificate text exceeds its layout bounds.');
        }
        $baselineX = (int) round($x * self::SCALE - ($bounds['min_x'] + $bounds['max_x']) / 2);
        $baselineY = (int) round($y * self::SCALE - ($bounds['min_y'] + $bounds['max_y']) / 2);
        if (imagettftext($canvas, $size * self::SCALE * .75, 0, $baselineX, $baselineY,
            imagecolorallocate($canvas, ...$color), $this->font($weight), $text) === false) {
            throw new \RuntimeException('Unable to draw certificate text.');
        }
    }

    private function literalText(string $text): string
    {
        return preg_replace('/&(#(?:x[a-fA-F0-9]+|[0-9]+);)/', '&#38;\\1', $text) ?? $text;
    }

    /** @return array{width:int,min_x:int,max_x:int,min_y:int,max_y:int} */
    private function measure(string $text, int $size, string $weight): array
    {
        $box = imagettfbbox($size * self::SCALE * .75, 0, $this->font($weight), $text);
        if ($box === false) {
            throw new \RuntimeException('Unable to measure certificate text.');
        }
        $xs = [$box[0], $box[2], $box[4], $box[6]];
        $ys = [$box[1], $box[3], $box[5], $box[7]];

        return ['width' => max($xs) - min($xs), 'min_x' => min($xs), 'max_x' => max($xs), 'min_y' => min($ys), 'max_y' => max($ys)];
    }

    private function font(string $weight): string
    {
        $path = $weight === 'Amiri'
            ? resource_path('certificates/paper/Amiri-Bold.ttf')
            : $this->asset('Cairo-'.$weight.'.ttf');
        if (! is_file($path)) {
            throw new \RuntimeException('Certificate font is unavailable.');
        }

        return $path;
    }

    private function asset(string $file): string
    {
        return resource_path('certificates/editorial-v1/'.$file);
    }

    private function visualDate(\DateTimeInterface $issuedAt): string
    {
        $date = CarbonImmutable::instance($issuedAt)->locale('ar');
        $digits = new \NumberFormatter('ar_EG@numbers=arab', \NumberFormatter::DECIMAL);
        $digits->setAttribute(\NumberFormatter::GROUPING_USED, 0);

        // imagettftext paints left-to-right. Paint the RTL components from
        // their visual left edge: year, shaped month, then day.
        $day = $digits->format((int) $date->format('j'));
        $digits->setAttribute(\NumberFormatter::MIN_INTEGER_DIGITS, 4);

        return $digits->format((int) $date->format('Y')).' '
            .CertificateText::shape($date->translatedFormat('F')).' '
            .$day;
    }

    private function qr(\GdImage $canvas, string $url, int $x, int $y, int $size = 184, int $margin = 16): void
    {
        $code = new QrCode(data: $url, errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: $size, margin: $margin, foregroundColor: new Color(...self::INK), backgroundColor: new Color(...self::PAPER));
        $qr = imagecreatefromstring((new PngWriter)->write($code)->getString());
        if (! $qr) {
            throw new \RuntimeException('Unable to draw certificate QR.');
        }
        try {
            imagecopy($canvas, $qr, $x * self::SCALE - (int) (imagesx($qr) / 2),
                $y * self::SCALE - (int) (imagesy($qr) / 2), 0, 0, imagesx($qr), imagesy($qr));
        } finally {
            imagedestroy($qr);
        }
    }
}
