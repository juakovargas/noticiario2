<?php

namespace App\Services\Video;

use App\Models\ScriptVideoRender;
use App\Services\Scripts\AiDisclosure;
use App\Services\Scripts\ScriptTextBlocks;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Turns an approved script and its audio into a captioned MP4.
 */
class ScriptVideoGenerator
{
    private const SIZES = ['vertical' => [1080, 1920], 'horizontal' => [1920, 1080]];

    private const CAPTION_LENGTH = 110;

    private const CREDITS_SECONDS = 5;

    /** A pause between sentences takes about as long as reading this many characters. */
    private const PAUSE_CHARACTERS = 6;

    public function __construct(
        private readonly ScriptTextBlocks $textBlocks,
        private readonly AiDisclosure $disclosure,
        private readonly VideoSlideDrawer $drawer,
    ) {
    }

    /**
     * Errors are kept in the render, not thrown.
     */
    public function generate(ScriptVideoRender $render): void
    {
        $render->update(['status' => 'processing', 'error_message' => null]);
        $directory = storage_path('app/private/tmp/video-'.Str::uuid());
        File::ensureDirectoryExists($directory);

        try {
            $duration = $this->build($render, $directory);

            $path = sprintf('scripts/%d/video/script_%d_video_%d.mp4', $render->script_id, $render->script_id, $render->id);
            $stream = fopen("{$directory}/video.mp4", 'rb');
            Storage::disk($render->video_disk)->put($path, $stream);
            fclose($stream);

            $render->update([
                'status' => 'completed',
                'video_path' => $path,
                'duration_seconds' => (int) round($duration),
                'generated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
            $render->update(['status' => 'failed', 'error_message' => Str::limit($exception->getMessage(), 1000)]);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function build(ScriptVideoRender $render, string $directory): float
    {
        $audio = $render->audioRender;
        if (! $audio?->audio_path || ! Storage::disk($audio->audio_disk)->exists($audio->audio_path)) {
            throw new RuntimeException('Audio file not found.');
        }

        File::put("{$directory}/audio.mp3", Storage::disk($audio->audio_disk)->get($audio->audio_path));
        $audioSeconds = $this->audioSeconds("{$directory}/audio.mp3");
        $slides = $this->slides($render, $audioSeconds);
        [$width, $height] = self::SIZES[$render->format] ?? self::SIZES['vertical'];

        $list = "ffconcat version 1.0\n";
        foreach ($slides as $index => $slide) {
            $this->drawer->draw($slide, $width, $height, sprintf('%s/slide%04d.png', $directory, $index));
            $list .= sprintf("file slide%04d.png\nduration %.3F\n", $index, $slide['seconds']);
        }
        // The concat reader ignores the last duration unless the last image is listed again.
        File::put("{$directory}/slides.txt", $list.sprintf("file slide%04d.png\n", count($slides) - 1));

        $total = $audioSeconds + self::CREDITS_SECONDS;
        Process::timeout(600)->path($directory)->run([
            config('services.ffmpeg.binary'), '-y', '-loglevel', 'error',
            '-f', 'concat', '-i', 'slides.txt', '-i', 'audio.mp3',
            '-filter_complex', '[0:v]fps=30,format=yuv420p[v];[1:a]apad[a]',
            '-map', '[v]', '-map', '[a]', '-t', sprintf('%.3F', $total),
            '-c:v', 'libx264', '-preset', 'veryfast', '-tune', 'stillimage', '-crf', '20',
            '-c:a', 'aac', '-b:a', '160k', '-movflags', '+faststart',
            '-metadata', 'comment='.$slides[0]['notice'],
            'video.mp4',
        ])->throw();

        return $total;
    }

    /**
     * Captions last in proportion to their length, which follows the voice closely.
     *
     * @return array<int, array<string, mixed>>
     */
    private function slides(ScriptVideoRender $render, float $audioSeconds): array
    {
        $script = $render->script;
        $type = $script->bulletinPromptRun?->bulletinType;
        $disclosure = $this->disclosure->for($script, $render->audioRender);
        $timezone = $type?->default_timezone ?: config('app.timezone');

        $common = [
            'header' => $type?->name ?: ($script->final_title ?: $script->title),
            'date' => ($script->bulletinPromptRun?->scheduled_for ?? $script->created_at)
                ->copy()->timezone($timezone)->locale($script->language ?: 'es')->isoFormat('LL'),
            'notice' => implode(' · ', [$disclosure['notice'], ...$disclosure['credits']]),
            'color' => $type?->newsCategory?->color,
        ];

        $captions = [];
        foreach ($this->textBlocks->for($script) as $block) {
            foreach ($this->captions($block['content']) as $caption) {
                $captions[] = ['headline' => $block['headline'], 'caption' => $caption, 'weight' => mb_strlen($caption) + self::PAUSE_CHARACTERS];
            }
        }

        if ($captions === []) {
            throw new RuntimeException('The script has no text to convert into video.');
        }

        $totalWeight = array_sum(array_column($captions, 'weight'));
        $elapsed = 0;
        $slides = [];

        foreach ($captions as $caption) {
            $elapsed += $caption['weight'];
            $slides[] = [
                ...$common,
                'headline' => $caption['headline'],
                'caption' => $caption['caption'],
                'progress' => $elapsed / $totalWeight,
                'seconds' => $audioSeconds * $caption['weight'] / $totalWeight,
            ];
        }

        $slides[] = [
            ...$common,
            'headline' => $disclosure['notice'],
            'caption' => implode("\n", array_filter([
                $disclosure['warning'],
                ...$disclosure['credits'],
                $disclosure['sources'] !== [] ? $disclosure['sources_label'].': '.implode(', ', $disclosure['sources']) : null,
            ])),
            'small' => true,
            'progress' => 1.0,
            'seconds' => self::CREDITS_SECONDS,
        ];

        return $slides;
    }

    /**
     * @return array<int, string>
     */
    private function captions(string $text): array
    {
        $captions = [];

        foreach (preg_split('/(?<=[.!?…])\s+/u', Str::squish($text)) ?: [] as $sentence) {
            $parts = max(1, (int) ceil(mb_strlen($sentence) / self::CAPTION_LENGTH));
            $target = mb_strlen($sentence) / $parts;
            $current = '';

            foreach (explode(' ', $sentence) as $word) {
                if ($current !== '' && mb_strlen($current) >= $target) {
                    $captions[] = $current;
                    $current = '';
                }
                $current = ltrim("{$current} {$word}");
            }

            if ($current !== '') {
                $captions[] = $current;
            }
        }

        return $captions;
    }

    private function audioSeconds(string $path): float
    {
        $seconds = (float) trim(Process::timeout(30)->run([
            config('services.ffmpeg.probe_binary'), '-v', 'error',
            '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $path,
        ])->throw()->output());

        if ($seconds <= 0) {
            throw new RuntimeException('The audio file has no duration.');
        }

        return $seconds;
    }
}
