<?php

namespace App\Services\Audio;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Free voices that run on this computer: https://github.com/OHF-Voice/piper1-gpl
 */
class PiperTextToSpeechService
{
    /**
     * A voice can only read its own language, and Piper names its files after it: es_ES-davefx-medium.onnx.
     */
    public function modelFor(?string $language): ?string
    {
        $language = substr(strtolower((string) $language), 0, 2);
        $model = config("services.piper.models.{$language}") ?: trim((string) config('services.piper.model_path'));

        if ($model === '' || $model === null) {
            return null;
        }

        $isOtherLanguage = $language !== ''
            && ! config("services.piper.models.{$language}")
            && preg_match('/^([a-z]{2})_[A-Z]{2}-/', basename($model), $matches) === 1
            && $matches[1] !== $language;

        return $isOtherLanguage ? null : $model;
    }

    /**
     * @return string MP3 audio
     */
    public function synthesize(string $text, ?string $language = null): string
    {
        $model = $this->modelFor($language);

        if (trim($text) === '') {
            throw new RuntimeException('The script has no text to convert into audio.');
        }

        if ($model === null || ! is_file($model)) {
            throw new RuntimeException($language
                ? sprintf('There is no Piper voice for the language "%s". Add it to PIPER_MODELS.', $language)
                : 'Piper voice model is not configured.');
        }

        $directory = storage_path('app/private/tmp/piper-'.Str::uuid());
        File::ensureDirectoryExists($directory);

        try {
            File::put("{$directory}/text.txt", $text);

            Process::timeout(300)->run([
                config('services.piper.binary'),
                '--model', $model,
                '--input-file', "{$directory}/text.txt",
                '--output-file', "{$directory}/voice.wav",
                '--sentence-silence', '0.3',
            ])->throw();

            Process::timeout(120)->run([
                config('services.ffmpeg.binary'), '-y', '-loglevel', 'error',
                '-i', "{$directory}/voice.wav", '-b:a', '128k', "{$directory}/voice.mp3",
            ])->throw();

            return File::get("{$directory}/voice.mp3");
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
