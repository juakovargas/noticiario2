<?php

namespace App\Services\Publishing;

use App\Models\Publication;
use App\Models\ScriptVideoRender;

/**
 * Adds a finished video to the list of its channels.
 */
class PublicationPlanner
{
    public function __construct(private readonly ChannelFinder $channelFinder) {}

    public function plan(ScriptVideoRender $render): void
    {
        $script = $render->script;
        $location = $script->bulletinPromptRun?->bulletinType?->location ?? $script->edition?->location;

        foreach ($this->channelFinder->find($location, $script->language) as $channel) {
            $publication = Publication::query()->firstOrNew(['script_id' => $script->id, 'social_channel_id' => $channel->id]);

            // A newer video replaces the waiting one, unless only the old one has the channel's format.
            $isBetter = ! $publication->exists
                || $render->format === $channel->video_format
                || $publication->videoRender?->format !== $channel->video_format;

            if ($publication->status === 'pending' && $isBetter) {
                $publication->fill(['script_video_render_id' => $render->id])->save();
            }
        }
    }
}
