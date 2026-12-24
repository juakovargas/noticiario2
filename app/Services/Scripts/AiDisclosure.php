<?php

namespace App\Services\Scripts;

use App\Models\Script;
use App\Models\ScriptAudioRender;

/**
 * The notice that tells the audience the bulletin is made with AI, and with which models.
 */
class AiDisclosure
{
    private const TEXTS = [
        'es' => [
            'notice' => 'Guion, voz y vídeo generados con IA',
            'warning' => 'Puede contener errores. Contrasta la información con las fuentes.',
            'script' => 'Guion', 'voice' => 'Voz', 'sources' => 'Fuentes', 'image' => 'Imagen de archivo adaptada',
        ],
        'en' => [
            'notice' => 'Script, voice and video generated with AI',
            'warning' => 'It may contain mistakes. Check the information with the sources.',
            'script' => 'Script', 'voice' => 'Voice', 'sources' => 'Sources', 'image' => 'Stock image, adapted',
        ],
        'fr' => [
            'notice' => 'Script, voix et vidéo générés par IA',
            'warning' => 'Peut contenir des erreurs. Vérifiez les informations auprès des sources.',
            'script' => 'Script', 'voice' => 'Voix', 'sources' => 'Sources', 'image' => "Image d'archive adaptée",
        ],
    ];

    private const VOICE_PROVIDERS = ['elevenlabs' => 'ElevenLabs', 'piper' => 'Piper'];

    /**
     * @return array{notice: string, warning: string, credits: array<int, string>, sources_label: string, image_label: string, sources: array<int, string>}
     */
    public function for(Script $script, ?ScriptAudioRender $audio = null): array
    {
        $texts = self::TEXTS[substr((string) $script->language, 0, 2)] ?? self::TEXTS['en'];
        $credits = [];

        if ($model = $this->scriptModel($script)) {
            $credits[] = "{$texts['script']}: {$model}";
        }

        if ($audio) {
            $voice = trim((self::VOICE_PROVIDERS[$audio->provider] ?? $audio->provider).' '.($audio->model_id ?: $audio->voice_id));
            $credits[] = "{$texts['voice']}: {$voice}";
        }

        return [
            'notice' => $texts['notice'],
            'warning' => $texts['warning'],
            'credits' => $credits,
            'sources_label' => $texts['sources'],
            'image_label' => $texts['image'],
            'sources' => $script->sourceReferences()
                ->whereNull('archived_at')
                ->whereNotIn('verification_status', ['broken', 'rejected'])
                ->pluck('source_name')
                // Whole sentences can end up here when a script mentions its sources.
                ->filter(fn (?string $name): bool => filled($name) && mb_strlen($name) <= 60)
                ->unique()->values()->all(),
        ];
    }

    private function scriptModel(Script $script): ?string
    {
        return $script->bulletinPromptRun?->aiRequestLogs()->where('status', 'success')->latest('id')->value('model')
            ?? data_get($script->metadata, 'ai_model');
    }
}
