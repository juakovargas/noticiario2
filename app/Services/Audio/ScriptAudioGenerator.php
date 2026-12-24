<?php

namespace App\Services\Audio;

use App\Models\Script;
use App\Models\ScriptAudioRender;
use App\Services\Scripts\ScriptTextBlocks;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ScriptAudioGenerator
{
    public function __construct(
        private readonly ElevenLabsTextToSpeechService $elevenLabs,
        private readonly PiperTextToSpeechService $piper,
        private readonly ScriptTextBlocks $textBlocks,
    ) {
    }

    /**
     * Create the audio of a script. Errors are kept in the returned render, not thrown.
     */
    public function generate(Script $script, ?int $userId = null): ScriptAudioRender
    {
        $usesPiper = config('services.tts.provider') === 'piper';
        $text = $this->textBlocks->spokenText($script);

        $render = $script->audioRenders()->create([
            'status' => 'pending',
            'provider' => $usesPiper ? 'piper' : 'elevenlabs',
            'voice_id' => $usesPiper ? $this->piperVoice($script->language) : $this->elevenLabsVoice($script->language),
            'model_id' => $usesPiper ? null : $this->configString('services.elevenlabs.default_model_id'),
            'output_format' => $usesPiper ? 'mp3' : $this->configString('services.elevenlabs.default_output_format'),
            'source_text' => $text,
            'audio_disk' => 'public',
            'character_count' => mb_strlen($text),
            'requested_by' => $userId,
        ]);

        try {
            $audio = $usesPiper
                ? $this->piper->synthesize($text, $script->language)
                : $this->elevenLabs->synthesize($text, $render->voice_id, $render->model_id, $render->output_format);

            $path = sprintf('scripts/%d/audio/script_%d_audio_%d.mp3', $script->id, $script->id, $render->id);
            Storage::disk('public')->put($path, $audio);

            $render->update([
                'status' => 'completed',
                'audio_path' => $path,
                'generated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $render->update([
                'status' => 'failed',
                'error_message' => Str::limit($exception->getMessage(), 1000, '...'),
            ]);
        }

        return $render;
    }

    private function elevenLabsVoice(?string $language): ?string
    {
        $code = substr(strtolower((string) $language), 0, 2);

        return config("services.elevenlabs.voices.{$code}") ?: $this->configString('services.elevenlabs.default_voice_id');
    }

    private function piperVoice(?string $language): ?string
    {
        $model = $this->piper->modelFor($language);

        return $model ? basename($model, '.onnx') : null;
    }

    private function configString(string $key): ?string
    {
        $value = trim((string) config($key));

        return $value === '' ? null : $value;
    }
}
