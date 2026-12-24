<?php

namespace App\Services\Video;

use GdImage;

/**
 * Draws one still of the video: header, headline, the sentence being read and the AI notice.
 */
class VideoSlideDrawer
{
    private const DEFAULT_COLOR = '#0e7490';

    private string $bold;

    private string $regular;

    public function __construct()
    {
        $this->bold = resource_path('fonts/Poppins-Bold.ttf');
        $this->regular = resource_path('fonts/Poppins-Medium.ttf');
    }

    /**
     * @param  array{header: string, date: string, headline: string|null, caption: string, notice: string, progress: float, color?: string|null, small?: bool}  $slide
     */
    public function draw(array $slide, int $width, int $height, string $path): void
    {
        $image = imagecreatetruecolor($width, $height);
        $margin = (int) round($width * ($width > $height ? 0.09 : 0.08));
        $unit = min($width, $height) / 1080;
        $textWidth = $width - 2 * $margin;
        [$red, $green, $blue] = $this->rgb($slide['color'] ?? null);

        for ($y = 0; $y < $height; $y++) {
            $shade = 0.55 - 0.42 * $y / $height;
            imageline($image, 0, $y, $width, $y, imagecolorallocate($image, (int) ($red * $shade), (int) ($green * $shade), (int) ($blue * $shade + 14)));
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        $soft = imagecolorallocate($image, 203, 213, 225);
        $accent = imagecolorallocate($image, min(255, $red + 70), min(255, $green + 70), min(255, $blue + 70));

        $top = (int) ($height * 0.09);
        imagefilledrectangle($image, $margin, $top, $margin + (int) (90 * $unit), $top + (int) (10 * $unit), $accent);
        $y = $this->text($image, $slide['header'], $this->bold, 34 * $unit, $margin, $top + (int) (34 * $unit), $textWidth, $white, 2);
        $this->text($image, $slide['date'], $this->regular, 25 * $unit, $margin, $y + (int) (6 * $unit), $textWidth, $soft, 1);

        $noticeTop = (int) ($height * 0.92);
        $area = $noticeTop - (int) (40 * $unit) - ($y + (int) (70 * $unit));
        $headlineSize = 52 * $unit;
        $captionSize = (($slide['small'] ?? false) ? 34 : 46) * $unit;
        $gap = (int) (50 * $unit);

        $headlineHeight = $slide['headline'] ? $this->height($slide['headline'], $this->bold, $headlineSize, $textWidth, 4) + $gap : 0;
        $captionHeight = $this->height($slide['caption'], $this->regular, $captionSize, $textWidth, 12);
        $textTop = $y + (int) (70 * $unit) + max(0, (int) (($area - $headlineHeight - $captionHeight) / 2));

        if ($slide['headline']) {
            $textTop = $this->text($image, $slide['headline'], $this->bold, $headlineSize, $margin, $textTop, $textWidth, $accent, 4) + $gap;
        }
        $this->text($image, $slide['caption'], $this->regular, $captionSize, $margin, $textTop, $textWidth, $white, 12);

        $this->text($image, $slide['notice'], $this->regular, 24 * $unit, $margin, $noticeTop, $textWidth, $soft, 2);
        imagefilledrectangle($image, 0, $height - (int) (12 * $unit), (int) ($width * $slide['progress']), $height, $accent);

        imagepng($image, $path, 1);
        imagedestroy($image);
    }

    private function text(GdImage $image, string $text, string $font, float $size, int $x, int $y, int $width, int $color, int $maxLines): int
    {
        $lineHeight = (int) round($size * 1.85);

        foreach ($this->wrap($text, $font, $size, $width, $maxLines) as $line) {
            imagettftext($image, $size, 0, $x, $y + (int) round($size * 1.25), $color, $font, $line);
            $y += $lineHeight;
        }

        return $y;
    }

    private function height(string $text, string $font, float $size, int $width, int $maxLines): int
    {
        return count($this->wrap($text, $font, $size, $width, $maxLines)) * (int) round($size * 1.85);
    }

    /**
     * @return array<int, string>
     */
    private function wrap(string $text, string $font, float $size, int $width, int $maxLines): array
    {
        $lines = [];

        foreach (explode("\n", $text) as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph)) ?: [] as $word) {
                $candidate = $line === '' ? $word : "{$line} {$word}";
                if ($line !== '' && $this->width($candidate, $font, $size) > $width) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $candidate;
                }
            }
            $lines[] = $line;
        }

        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $lines[$maxLines - 1] = rtrim($lines[$maxLines - 1], ' ,.;:').'…';
        }

        return $lines;
    }

    private function width(string $text, string $font, float $size): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return abs($box[2] - $box[0]);
    }

    /**
     * @return array{int, int, int}
     */
    private function rgb(?string $color): array
    {
        $hex = preg_match('/^#[0-9a-f]{6}$/i', (string) $color) ? $color : self::DEFAULT_COLOR;

        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }
}
