<?php

namespace App\Services\PromptGeneration;

use App\Models\BulletinPromptRun;
use App\Models\Location;
use App\Models\NewsCategory;
use App\Models\NewsItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Picks the imported news a bulletin should be written from: right place, topic and time window,
 * with the same story from several sources grouped together.
 */
class BulletinNewsSelector
{
    private const CANDIDATE_LIMIT = 200;

    private const MINIMUM_STORIES = 8;

    private const SAME_STORY_SIMILARITY = 0.5;

    public function __construct(private readonly BulletinCoverageWindowResolver $coverageWindowResolver)
    {
    }

    /**
     * @return array<int, array{id: int, title: string, summary: string|null, url: string|null, published_at: string|null, sources: array<int, string>}>
     */
    public function select(BulletinPromptRun $run): array
    {
        $run->loadMissing(['bulletinType.location', 'bulletinType.newsCategory', 'edition']);
        $limit = max(self::MINIMUM_STORIES, 2 * (int) $run->bulletinType?->max_news_items);

        $chosenByEditor = $run->edition
            ? $run->edition->newsItems()->with('source')->wherePivot('included_in_script', true)->get()
            : collect();

        $candidates = $this->candidates($run)->reject(fn (NewsItem $item): bool => $chosenByEditor->contains('id', $item->id));
        $stories = $this->groupStories($chosenByEditor->concat($candidates));

        return $stories
            ->sortBy([
                fn (array $a, array $b): int => $chosenByEditor->contains('id', $b['lead']->id) <=> $chosenByEditor->contains('id', $a['lead']->id),
                fn (array $a, array $b): int => ($b['lead']->status === 'selected') <=> ($a['lead']->status === 'selected'),
                fn (array $a, array $b): int => $b['sources']->count() <=> $a['sources']->count(),
                fn (array $a, array $b): int => $b['lead']->editorial_priority <=> $a['lead']->editorial_priority,
                fn (array $a, array $b): int => $this->publishedAt($b['lead']) <=> $this->publishedAt($a['lead']),
            ])
            ->take($limit)
            ->map(fn (array $story): array => [
                'id' => $story['lead']->id,
                'title' => $this->plainText($story['lead']->title, 250),
                'summary' => $this->plainText($story['lead']->summary ?: $story['lead']->body, 500) ?: null,
                'url' => $story['lead']->source_url,
                'published_at' => $this->publishedAt($story['lead'])?->toIso8601String(),
                'sources' => $story['sources']->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, NewsItem>
     */
    private function candidates(BulletinPromptRun $run): Collection
    {
        $type = $run->bulletinType;
        $window = $this->coverageWindowResolver->resolve($run);
        $scheduledFor = $window['scheduled_for'];

        // News is always in the past, even for bulletins that look ahead, so those use the last day too.
        $to = $window['coverage_to']?->lessThan($scheduledFor) ? $window['coverage_to'] : $scheduledFor;
        $from = $window['coverage_from']?->lessThan($to) ? $window['coverage_from'] : $to->copy()->subDay();

        // The query builder writes dates as they are, so both ends must be in the application's timezone.
        $between = [
            $from->copy()->timezone(config('app.timezone')),
            $to->copy()->timezone(config('app.timezone')),
        ];

        return NewsItem::query()
            ->with('source')
            ->whereIn('status', ['collected', 'selected'])
            ->where(fn (Builder $query) => $query
                ->whereNull('news_source_id')
                ->orWhereHas('source', fn (Builder $source) => $source->where('is_demo', false)))
            // The seeded example news points to example.com and must not reach a real bulletin.
            ->where(fn (Builder $query) => $query->whereNull('source_url')->orWhere('source_url', 'not like', 'https://example.com/%'))
            ->where(fn (Builder $query) => $query
                ->whereBetween('published_at', $between)
                ->orWhere(fn (Builder $undated) => $undated->whereNull('published_at')->whereBetween('collected_at', $between)))
            ->when($type?->location && $type->location->type !== 'global', fn (Builder $query) => $this->filterByLocation($query, $type->location))
            ->when($type?->newsCategory && $type->newsCategory->slug !== 'general', fn (Builder $query) => $query
                ->whereIn('news_category_id', $this->withDescendants(NewsCategory::class, $type->newsCategory->id)))
            ->orderByRaw("status = 'selected' desc")
            ->orderByDesc('published_at')
            ->limit(self::CANDIDATE_LIMIT)
            ->get();
    }

    /**
     * News filed under the place or inside it, plus news from wider areas that mention it by name:
     * a national sports feed is the usual source for a bulletin about one city.
     */
    private function filterByLocation(Builder $query, Location $location): void
    {
        $name = '%'.addcslashes($location->name, '%_\\').'%';

        $query->where(fn (Builder $place) => $place
            ->whereIn('location_id', $this->withDescendants(Location::class, $location->id))
            ->orWhere('title', 'like', $name)
            ->orWhere('summary', 'like', $name));
    }

    /**
     * @param  class-string<Location|NewsCategory>  $model
     * @return array<int, int>
     */
    private function withDescendants(string $model, int $id): array
    {
        $ids = [$id];
        $level = [$id];

        while ($level !== []) {
            $level = $model::query()->whereIn('parent_id', $level)->whereNotIn('id', $ids)->pluck('id')->all();
            $ids = [...$ids, ...$level];
        }

        return $ids;
    }

    /**
     * @param  Collection<int, NewsItem>  $items
     * @return Collection<int, array{lead: NewsItem, words: array<int, string>, sources: Collection<int, string>}>
     */
    private function groupStories(Collection $items): Collection
    {
        $stories = [];

        foreach ($items as $item) {
            $words = $this->significantWords($item->title);
            $source = $item->source?->name;

            foreach ($stories as $index => $story) {
                if ($this->similarity($story['words'], $words) >= self::SAME_STORY_SIMILARITY) {
                    if ($source && ! $story['sources']->contains($source)) {
                        $stories[$index]['sources']->push($source);
                    }

                    continue 2;
                }
            }

            $stories[] = ['lead' => $item, 'words' => $words, 'sources' => collect($source ? [$source] : [])];
        }

        return collect($stories);
    }

    /**
     * @return array<int, string>
     */
    private function significantWords(string $title): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', Str::lower(Str::ascii($title))) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $word): bool => mb_strlen($word) > 3 || ctype_digit($word))));
    }

    private function similarity(array $first, array $second): float
    {
        $union = count(array_unique([...$first, ...$second]));

        return $union === 0 ? 0.0 : count(array_intersect($first, $second)) / $union;
    }

    private function publishedAt(NewsItem $item): ?\Illuminate\Support\Carbon
    {
        return $item->published_at ?? $item->collected_at;
    }

    private function plainText(?string $text, int $limit): string
    {
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', (string) $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return Str::limit(Str::squish($text), $limit);
    }
}
