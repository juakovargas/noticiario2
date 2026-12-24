<?php

namespace App\Services\Publishing;

use App\Models\Publication;
use App\Services\Scripts\AiDisclosure;
use Illuminate\Support\Str;

/**
 * Writes the text that goes with a video. It always says that it is made with AI, and with which models.
 */
class PublicationText
{
    /** X allows 280, but counts names such as Space.com as 23-character links. */
    private const LIMITS = ['x' => 250, 'tiktok' => 2200, 'instagram' => 2200];

    private const DEFAULT_LIMIT = 4500;

    public function __construct(private readonly AiDisclosure $disclosure) {}

    public function for(Publication $publication): string
    {
        $script = $publication->script;
        $disclosure = $this->disclosure->for($script, $publication->videoRender?->audioRender);
        $limit = self::LIMITS[$publication->channel->platform] ?? self::DEFAULT_LIMIT;

        $title = trim((string) ($script->final_title ?: $script->title));
        $notice = Str::limit(implode(' · ', [$disclosure['notice'], ...$disclosure['credits']]), 160);
        $sources = $disclosure['sources'] === [] ? '' : $disclosure['sources_label'].': '.implode(', ', $disclosure['sources']);

        // The title and the notice always fit. The rest is added while there is room.
        $title = Str::limit($title, $limit - mb_strlen($notice) - 5);
        $parts = ['title' => $title, 'description' => '', 'notice' => $notice, 'sources' => '', 'hashtags' => ''];
        $optional = [
            'hashtags' => implode(' ', array_slice($script->hashtags ?? [], 0, 5)),
            'sources' => $sources,
            'description' => trim((string) $script->short_description),
        ];

        foreach ($optional as $key => $value) {
            $withPart = [...$parts, $key => $value];

            if (mb_strlen($this->join($withPart)) <= $limit) {
                $parts = $withPart;
            }
        }

        return $this->join($parts);
    }

    private function join(array $parts): string
    {
        return implode("\n\n", array_filter($parts, fn (string $part): bool => $part !== ''));
    }
}
