<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\BulletinPromptRun;
use App\Models\BulletinType;
use App\Models\Location;
use App\Models\NewsCategory;
use App\Models\NewsItem;
use App\Models\NewsSource;
use App\Models\SourceReference;
use App\Services\EditorialReview\SourceReferenceExtractor;
use App\Services\Pipelines\BulletinPromptRunPipeline;
use App\Services\PromptGeneration\BulletinPromptRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BulletinNewsPromptTest extends TestCase
{
    use RefreshDatabase;

    private Location $spain;

    private Location $albacete;

    private NewsCategory $sports;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-05-10 12:00:00');
        $this->spain = Location::factory()->create(['name' => 'Spain', 'type' => 'country']);
        $this->albacete = Location::factory()->create(['name' => 'Albacete', 'type' => 'city', 'parent_id' => $this->spain->id]);
        $this->sports = NewsCategory::factory()->create(['name' => 'Sports', 'slug' => 'sports']);
    }

    public function test_prompt_contains_only_recent_news_for_the_place_and_topic(): void
    {
        $this->news('Local derby ends in a draw', ['location_id' => $this->albacete->id]);
        $this->news('National cup: Albacete reaches the final', ['location_id' => $this->spain->id]);
        $this->news('Madrid marathon breaks its record', ['location_id' => $this->spain->id]);
        $this->news('City council approves budget', ['location_id' => $this->albacete->id, 'news_category_id' => NewsCategory::factory()->create()->id]);
        $this->news('Last week match report', ['location_id' => $this->albacete->id, 'published_at' => now()->subWeek()]);
        $this->news('Rejected rumour about a signing', ['location_id' => $this->albacete->id, 'status' => 'rejected']);
        $this->news('Demo placeholder story', ['location_id' => $this->albacete->id, 'news_source_id' => NewsSource::factory()->create(['is_demo' => true])->id]);

        $prompt = $this->promptFor($this->bulletin());

        $this->assertStringContainsString('Local derby ends in a draw', $prompt);
        $this->assertStringContainsString('Albacete reaches the final', $prompt);
        foreach (['marathon', 'budget', 'Last week', 'rumour', 'placeholder'] as $unwanted) {
            $this->assertStringNotContainsString($unwanted, $prompt);
        }
    }

    public function test_country_bulletin_includes_news_from_its_cities(): void
    {
        $this->news('Local derby ends in a draw', ['location_id' => $this->albacete->id]);

        $this->assertStringContainsString('Local derby', $this->promptFor($this->bulletin(['location_id' => $this->spain->id])));
    }

    public function test_window_respects_the_bulletin_timezone(): void
    {
        $this->news('Published just now', ['location_id' => $this->albacete->id, 'published_at' => now()->subMinutes(5)]);

        $prompt = $this->promptFor($this->bulletin(['default_timezone' => 'America/New_York', 'coverage_mode' => 'last_24_hours']));

        $this->assertStringContainsString('Published just now', $prompt);
    }

    public function test_the_same_story_from_two_sources_is_grouped_and_goes_first(): void
    {
        $this->news('Unrelated tennis result today', ['published_at' => now()->subMinutes(5)]);
        $this->news('Albacete signs striker Garcia until 2028', ['news_source_id' => $this->source('Daily A'), 'published_at' => now()->subHours(3)]);
        $this->news('Albacete signs striker Garcia', ['news_source_id' => $this->source('Daily B'), 'published_at' => now()->subHours(4)]);

        $run = $this->runFor($this->bulletin());
        app(BulletinPromptRunService::class)->generatePrompt($run);
        $stories = $run->fresh()->metadata['news_items'];

        $this->assertCount(2, $stories);
        $this->assertSame(['Daily A', 'Daily B'], $stories[0]['sources']);
    }

    public function test_script_keeps_the_news_it_was_written_from_as_sources_to_check(): void
    {
        $item = $this->news('Local derby ends in a draw', ['source_url' => 'https://www.example.com/derby']);
        $service = app(BulletinPromptRunService::class);
        $run = $this->runFor($this->bulletin());
        $service->generatePrompt($run);
        $service->saveResponse($run, 'The derby ended in a draw.');

        $script = $service->createScript($run->fresh());

        $this->assertDatabaseHas('source_references', [
            'script_id' => $script->id,
            'news_item_id' => $item->id,
            'source_domain' => 'example.com',
            'verification_status' => 'pending',
        ]);
    }

    public function test_pipeline_does_not_ask_the_ai_to_write_without_news(): void
    {
        Http::fake();
        $provider = AiProvider::factory()->create();

        $summary = app(BulletinPromptRunPipeline::class)->run(
            $this->runFor($this->bulletin(['preferred_ai_provider_id' => $provider->id])),
            null,
            ['allow_ai_call' => true],
        );

        $this->assertFalse($summary['success']);
        $this->assertSame('news_selection', $summary['failed_step']);
        Http::assertNothingSent();
    }

    public function test_pages_used_by_gemini_search_are_saved_as_sources(): void
    {
        $run = $this->runFor($this->bulletin());
        $run->update(['metadata' => ['ai_response_metadata' => ['grounding' => [
            'webSearchQueries' => ['albacete'],
            'groundingChunks' => [['web' => ['uri' => 'https://news.example.com/a', 'title' => 'News A']]],
        ]]]]);

        app(SourceReferenceExtractor::class)->extractFromBulletinPromptRun($run);

        $this->assertSame(['https://news.example.com/a'], SourceReference::query()->pluck('source_url')->all());
    }

    public function test_command_imports_active_feeds_and_survives_a_broken_one(): void
    {
        $feed = '<rss><channel><item><guid>1</guid><title>From the feed</title><link>https://ok.example.com/1</link><pubDate>Sun, 10 May 2026 10:00:00 GMT</pubDate></item></channel></rss>';
        Http::fake(['ok.example.com/*' => Http::response($feed), 'broken.example.com/*' => Http::failedConnection()]);
        NewsSource::factory()->create(['name' => 'Broken', 'type' => 'rss', 'feed_url' => 'https://broken.example.com/rss']);
        NewsSource::factory()->create(['type' => 'rss', 'feed_url' => 'https://ok.example.com/rss']);
        NewsSource::factory()->create(['type' => 'rss', 'feed_url' => 'https://off.example.com/rss', 'is_active' => false]);

        $this->artisan('noticiario:import-news')->expectsOutputToContain('Broken')->assertSuccessful();
        $this->artisan('noticiario:import-news')->assertSuccessful();

        $this->assertSame(['From the feed'], NewsItem::query()->pluck('title')->all());
    }

    private function bulletin(array $attributes = []): BulletinType
    {
        return BulletinType::factory()->create([
            'location_id' => $this->albacete->id,
            'news_category_id' => $this->sports->id,
            ...$attributes,
        ]);
    }

    private function runFor(BulletinType $type): BulletinPromptRun
    {
        return app(BulletinPromptRunService::class)->createFromBulletinType($type);
    }

    private function promptFor(BulletinType $type): string
    {
        return app(BulletinPromptRunService::class)->generatePrompt($this->runFor($type));
    }

    private function source(string $name): int
    {
        return NewsSource::factory()->create(['name' => $name])->id;
    }

    private function news(string $title, array $attributes = []): NewsItem
    {
        return NewsItem::factory()->create([
            'title' => $title,
            'summary' => 'Summary of the story.',
            'status' => 'collected',
            'news_category_id' => $this->sports->id,
            'location_id' => $this->albacete->id,
            'published_at' => now()->subHour(),
            'collected_at' => now(),
            ...$attributes,
        ]);
    }
}
