<?php

namespace App\Http\Controllers\Editor;

use App\Http\Controllers\Controller;
use App\Models\Language;
use App\Models\Location;
use App\Models\ScriptVideoRender;
use App\Models\SocialChannel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SocialChannelController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Editor/SocialChannels/Index', [
            'channels' => SocialChannel::query()
                ->with(['location:id,name', 'language:id,name'])
                ->withCount(['publications as pending_count' => fn ($query) => $query->where('status', 'pending')])
                ->orderBy('name')
                ->get(),
            'locations' => Location::query()->orderBy('name')->get(['id', 'name']),
            'languages' => Language::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'platforms' => SocialChannel::PLATFORMS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        SocialChannel::query()->create($this->validated($request));

        return to_route('editor.social-channels.index')->with('success', 'channels.saved');
    }

    public function update(Request $request, SocialChannel $socialChannel): RedirectResponse
    {
        $socialChannel->update($this->validated($request));

        return to_route('editor.social-channels.index')->with('success', 'channels.saved');
    }

    public function destroy(SocialChannel $socialChannel): RedirectResponse
    {
        $socialChannel->publications()->where('status', 'pending')->update(['status' => 'skipped']);
        $socialChannel->delete();

        return to_route('editor.social-channels.index')->with('success', 'channels.deleted');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'platform' => ['required', Rule::in(SocialChannel::PLATFORMS)],
            'url' => ['nullable', 'url:http,https', 'max:2048'],
            'location_id' => ['required', 'exists:locations,id'],
            'language_id' => ['nullable', 'exists:languages,id'],
            'video_format' => ['required', Rule::in(ScriptVideoRender::FORMATS)],
            'is_active' => ['required', 'boolean'],
        ]);
    }
}
