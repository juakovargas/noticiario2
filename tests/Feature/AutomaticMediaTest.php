<?php

namespace Tests\Feature;

use App\Jobs\ProduceScriptMediaJob;
use App\Models\AiProvider;
use App\Models\BulletinType;
use App\Models\EditorialSchedule;
use App\Models\NewsItem;
use App\Models\Script;
use App\Models\ScriptVideoRender;
use App\Services\Video\ScriptVideoGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class AutomaticMediaTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        putenv('OPENAI_API_KEY=test');
        $_ENV['OPENAI_API_KEY'] = $_SERVER['OPENAI_API_KEY'] = 'test';
        config(['services.tts.provider' => 'elevenlabs', 'services.elevenlabs.api_key' => 'k']);
        Http::fake([
            'api.elevenlabs.io/*' => Http::response('mp3'),
            '*' => Http::response(['choices' => [['message' => ['content' => 'Albacete wins at home.'], 'finish_reason' => 'stop']], 'model' => 'gpt-test']),
        ]);
        $this->mock(ScriptVideoGenerator::class)->shouldReceive('generate')
            ->andReturnUsing(function (ScriptVideoRender $render): void {
                $this->assertSame('public', $render->video_disk);
                $render->update(['status' => 'completed']);
            });
    }

    protected function tearDown(): void
    {
        putenv('OPENAI_API_KEY');
        unset($_ENV['OPENAI_API_KEY'], $_SERVER['OPENAI_API_KEY']);

        parent::tearDown();
    }

    public function test_a_due_bulletin_without_approval_ends_with_its_videos_made(): void
    {
        $script = $this->runDueBulletin(['requires_approval' => false, 'auto_generate_video' => true, 'video_format' => 'both']);

        $this->assertTrue($script->isApproved());
        $this->assertSame(1, $script->audioRenders()->where('status', 'completed')->count());
        $this->assertEqualsCanonicalizing(['vertical', 'horizontal'], $script->videoRenders()->pluck('format')->all());
    }

    public function test_with_approval_nothing_is_made_until_a_person_approves(): void
    {
        $script = $this->runDueBulletin(['requires_approval' => true, 'auto_generate_video' => true]);
        $this->assertSame(0, $script->audioRenders()->count());

        $script->reviewItems()->create(['title' => 'Item', 'verification_status' => 'verified']);
        $this->actingAs($this->createUserWithPermissions(['editor.access']))
            ->post(route('editor.scripts.review.approve', $script));

        $this->assertSame(['vertical'], $script->videoRenders()->pluck('format')->all());
    }

    public function test_bulletins_do_not_make_media_unless_asked(): void
    {
        $script = $this->runDueBulletin(['requires_approval' => false]);

        $this->assertTrue($script->isApproved());
        $this->assertSame(0, $script->audioRenders()->count());
    }

    public function test_repeating_the_job_does_not_pay_for_the_same_audio_again(): void
    {
        $script = $this->runDueBulletin(['requires_approval' => false, 'auto_generate_video' => true]);

        ProduceScriptMediaJob::dispatchSync($script->id);

        $this->assertSame(1, $script->audioRenders()->count());
        $this->assertSame(1, $script->videoRenders()->count());
    }

    public function test_nothing_is_made_if_the_approval_is_withdrawn_while_waiting(): void
    {
        Queue::fake();
        $script = $this->runDueBulletin(['requires_approval' => false, 'auto_generate_video' => true]);
        Queue::assertPushed(ProduceScriptMediaJob::class, 1);
        $script->withdrawApproval()->save();

        app()->call([new ProduceScriptMediaJob($script->id), 'handle']);

        $this->assertSame(0, $script->audioRenders()->count());
    }

    private function runDueBulletin(array $attributes): Script
    {
        NewsItem::factory()->create(['title' => 'Albacete wins', 'status' => 'collected', 'published_at' => now()->subHour(), 'news_source_id' => null]);
        $type = BulletinType::factory()->create([
            'preferred_ai_provider_id' => AiProvider::factory()->create()->id,
            ...$attributes,
        ]);
        EditorialSchedule::factory()->create([
            'bulletin_type_id' => $type->id,
            'is_active' => true,
            'run_frequency' => 'daily',
            'auto_create_prompt_run' => true,
            'auto_generate_prompt' => true,
            'auto_run_pipeline' => true,
            'auto_generate_ai_response' => true,
            'next_run_at' => now()->subMinute(),
        ]);

        $this->artisan('noticiario:create-due-runs')->assertSuccessful();

        return Script::query()->firstOrFail();
    }
}
