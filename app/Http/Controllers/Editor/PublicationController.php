<?php

namespace App\Http\Controllers\Editor;

use App\Http\Controllers\Controller;
use App\Models\Publication;
use App\Services\Publishing\PublicationText;
use App\Services\Video\ScriptMediaProducer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PublicationController extends Controller
{
    public function __construct(
        private readonly PublicationText $text,
        private readonly ScriptMediaProducer $mediaProducer,
    ) {}

    public function index(Request $request): Response
    {
        $status = in_array($request->query('status'), Publication::STATUSES, true) ? $request->query('status') : 'pending';

        return Inertia::render('Editor/Publications/Index', [
            'status' => $status,
            'counts' => Publication::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            'publications' => Publication::query()
                ->with(['script.bulletinPromptRun', 'channel.location:id,name', 'videoRender.audioRender'])
                ->where('status', $status)
                ->whereHas('script')
                ->latest('id')
                ->paginate(10)
                ->withQueryString()
                ->through(fn (Publication $publication): array => [
                    'id' => $publication->id,
                    'status' => $publication->status,
                    'title' => $publication->script->final_title ?: $publication->script->title,
                    'script_url' => route('editor.scripts.show', $publication->script),
                    'language' => $publication->script->language,
                    'channel' => $publication->channel->only(['name', 'platform', 'url']),
                    'location' => $publication->channel->location?->name,
                    'text' => $this->text->for($publication),
                    'video_url' => $publication->videoRender->video_path
                        ? Storage::disk($publication->videoRender->video_disk)->url($publication->videoRender->video_path)
                        : null,
                    'download_url' => route('editor.scripts.video-renders.download', [$publication->script, $publication->videoRender]),
                    'can_publish' => $this->canPublish($publication),
                    'published_url' => $publication->published_url,
                    'published_at' => $publication->published_at?->toIso8601String(),
                ]),
        ]);
    }

    public function update(Request $request, Publication $publication): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Publication::STATUSES)],
            'published_url' => ['nullable', 'url:http,https', 'max:2048'],
        ]);

        $isPublished = $data['status'] === 'published';

        if ($isPublished && ! $this->canPublish($publication)) {
            return back()->with('error', 'publications.cannotPublish');
        }

        $publication->update([
            'status' => $data['status'],
            'published_url' => $isPublished ? ($data['published_url'] ?? null) : null,
            'published_at' => $isPublished ? now() : null,
            'published_by' => $isPublished ? $request->user()->id : null,
        ]);

        return back()->with('success', 'publications.saved');
    }

    /**
     * The script must still be approved, and the video must have been made from its current text.
     */
    private function canPublish(Publication $publication): bool
    {
        return $publication->script->isApproved()
            && $this->mediaProducer->isMadeFromCurrentText($publication->videoRender);
    }
}
