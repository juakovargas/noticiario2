<?php

namespace App\Http\Controllers\Editor;

use App\Http\Controllers\Controller;
use App\Models\Script;
use App\Models\ScriptAudioRender;
use App\Services\Audio\ScriptAudioGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ScriptAudioRenderController extends Controller
{
    public function store(Request $request, Script $script, ScriptAudioGenerator $audioGenerator): RedirectResponse
    {
        if (! $script->isApproved()) {
            return back()->with('error', 'Approve the script before generating audio.');
        }

        $render = $audioGenerator->generate($script, $request->user()?->id);

        return $render->status === 'completed'
            ? back()->with('success', 'Audio generated successfully.')
            : back()->with('error', $this->flashMessageFor((string) $render->error_message));
    }

    public function download(Script $script, ScriptAudioRender $audioRender): StreamedResponse|RedirectResponse
    {
        if ($audioRender->script_id !== $script->id) {
            abort(404);
        }

        if (! $audioRender->audio_path || ! Storage::disk($audioRender->audio_disk)->exists($audioRender->audio_path)) {
            return back()->with('error', 'Audio file not found.');
        }

        return Storage::disk($audioRender->audio_disk)->download($audioRender->audio_path);
    }

    private function flashMessageFor(string $message): string
    {
        return in_array($message, [
            'The script has no text to convert into audio.',
            'ElevenLabs API key is not configured.',
            'ElevenLabs voice ID is not configured.',
            'ElevenLabs model ID is not configured.',
            'ElevenLabs returned an empty audio response.',
            'Piper voice model is not configured.',
        ], true)
            ? $message
            : 'Audio generation failed.';
    }
}
