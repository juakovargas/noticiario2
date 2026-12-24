<?php

namespace App\Services\Video;

use App\Jobs\ProduceScriptMediaJob;
use App\Models\BulletinType;
use App\Models\Script;
use App\Models\ScriptAudioRender;
use App\Models\ScriptVideoRender;
use App\Services\Audio\ScriptAudioGenerator;
use App\Services\Scripts\ScriptTextBlocks;

/**
 * Makes the audio and video of approved scripts whose bulletin asks for it.
 */
class ScriptMediaProducer
{
    public function __construct(
        private readonly ScriptAudioGenerator $audioGenerator,
        private readonly ScriptVideoGenerator $videoGenerator,
        private readonly ScriptTextBlocks $textBlocks,
    ) {
    }

    public function queueIfWanted(Script $script): void
    {
        if ($this->isWanted($script)) {
            ProduceScriptMediaJob::dispatch($script->id);
        }
    }

    /**
     * Safe to run again: audio and videos already made for the current text are kept.
     */
    public function produce(Script $script): void
    {
        // The approval may have been withdrawn while this waited in the queue.
        if (! $this->isWanted($script)) {
            return;
        }

        $audio = $this->currentAudio($script) ?? $this->audioGenerator->generate($script);

        if ($audio->status !== 'completed') {
            return;
        }

        $wanted = $script->bulletinPromptRun->bulletinType->video_format;

        foreach ($wanted === BulletinType::VIDEO_FORMAT_BOTH ? ScriptVideoRender::FORMATS : [$wanted] as $format) {
            $attributes = ['script_audio_render_id' => $audio->id, 'format' => $format];

            if (! $script->videoRenders()->where($attributes)->where('status', '!=', 'failed')->exists()) {
                $this->videoGenerator->generate($script->videoRenders()->create($attributes));
            }
        }
    }

    /**
     * The latest audio, unless the text changed after it was made.
     */
    public function currentAudio(Script $script): ?ScriptAudioRender
    {
        $audio = $script->audioRenders()->where('status', 'completed')->latest('id')->first();

        return $audio?->source_text === $this->textBlocks->spokenText($script) ? $audio : null;
    }

    public function isMadeFromCurrentText(ScriptVideoRender $render): bool
    {
        return $render->audioRender?->source_text === $this->textBlocks->spokenText($render->script);
    }

    private function isWanted(Script $script): bool
    {
        return $script->isApproved() && (bool) $script->bulletinPromptRun?->bulletinType?->auto_generate_video;
    }
}
