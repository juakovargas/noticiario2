<?php

namespace App\Http\Controllers\Editor;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateScriptVideoJob;
use App\Models\Script;
use App\Models\ScriptVideoRender;
use App\Services\Scripts\ScriptTextBlocks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ScriptVideoRenderController extends Controller
{
    public function store(Request $request, Script $script, ScriptTextBlocks $textBlocks): RedirectResponse
    {
        $data = $request->validate(['format' => ['required', Rule::in(ScriptVideoRender::FORMATS)]]);

        if (! $script->isApproved()) {
            return back()->with('error', 'Approve the script before generating the video.');
        }

        $audio = $script->audioRenders()->where('status', 'completed')->latest('id')->first();

        if (! $audio) {
            return back()->with('error', 'Generate the audio before the video.');
        }

        if ($audio->source_text !== $textBlocks->spokenText($script)) {
            return back()->with('error', 'The text changed after the audio was made. Generate the audio again.');
        }

        $render = $script->videoRenders()->create([
            'script_audio_render_id' => $audio->id,
            'format' => $data['format'],
            'requested_by' => $request->user()?->id,
        ]);

        GenerateScriptVideoJob::dispatch($render->id);

        return back()->with('success', 'The video is being generated.');
    }

    public function download(Script $script, ScriptVideoRender $videoRender): StreamedResponse|RedirectResponse
    {
        abort_if($videoRender->script_id !== $script->id, 404);

        if (! $videoRender->video_path || ! Storage::disk($videoRender->video_disk)->exists($videoRender->video_path)) {
            return back()->with('error', 'Video file not found.');
        }

        return Storage::disk($videoRender->video_disk)->download($videoRender->video_path);
    }
}
