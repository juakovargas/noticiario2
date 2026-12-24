<?php

namespace App\Services\Publishing;

use App\Models\Location;
use App\Models\SocialChannel;
use Illuminate\Support\Collection;

/**
 * Chooses the channels for a place and language.
 */
class ChannelFinder
{
    /**
     * A place without a channel uses the one of the area it belongs to, so Albacete goes to Spain.
     * The global channel is only for global bulletins.
     *
     * @return Collection<int, SocialChannel>
     */
    public function find(?Location $location, ?string $languageCode): Collection
    {
        $visited = [];

        for ($place = $location; $place && ! in_array($place->id, $visited, true); $place = $place->parent) {
            if ($place->type === 'global' && $place->id !== $location->id) {
                break;
            }

            $visited[] = $place->id;
            $channels = SocialChannel::query()
                ->where('is_active', true)
                ->where('location_id', $place->id)
                ->where(fn ($query) => $query
                    ->whereNull('language_id')
                    ->orWhereHas('language', fn ($language) => $language->where('code', $languageCode)))
                ->orderBy('name')
                ->get();

            if ($channels->isNotEmpty()) {
                return $channels;
            }
        }

        return collect();
    }
}
