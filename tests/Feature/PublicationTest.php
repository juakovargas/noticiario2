<?php

namespace Tests\Feature;

use App\Models\BulletinPromptRun;
use App\Models\BulletinType;
use App\Models\Language;
use App\Models\Location;
use App\Models\Publication;
use App\Models\Script;
use App\Models\ScriptVideoRender;
use App\Models\SocialChannel;
use App\Services\Publishing\ChannelFinder;
use App\Services\Publishing\PublicationPlanner;
use App\Services\Publishing\PublicationText;
use App\Services\Scripts\ScriptTextBlocks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class PublicationTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private Location $global;

    private Location $spain;

    private Location $albacete;

    protected function setUp(): void
    {
        parent::setUp();

        $this->global = Location::factory()->create(['name' => 'Global', 'type' => 'global', 'parent_id' => null]);
        $this->spain = Location::factory()->create(['name' => 'Spain', 'type' => 'country', 'parent_id' => $this->global->id]);
        $this->albacete = Location::factory()->create(['name' => 'Albacete', 'type' => 'city', 'parent_id' => $this->spain->id]);
    }

    public function test_the_nearest_channel_with_the_language_is_used(): void
    {
        $french = Language::query()->firstOrCreate(['code' => 'fr'], ['name' => 'French', 'is_active' => true]);
        $this->channel('World', $this->global);
        $this->channel('Spain', $this->spain);
        $this->channel('Albacete FR', $this->albacete, ['language_id' => $french->id]);
        $finder = app(ChannelFinder::class);

        $this->assertSame(['Spain'], $finder->find($this->albacete, 'es')->pluck('name')->all());
        $this->assertSame(['Albacete FR'], $finder->find($this->albacete, 'fr')->pluck('name')->all());
        $this->assertSame(['World'], $finder->find($this->global, 'es')->pluck('name')->all());

        SocialChannel::query()->where('name', 'Spain')->update(['is_active' => false]);
        $this->assertTrue($finder->find($this->albacete, 'es')->isEmpty());
    }

    public function test_a_channel_gets_one_video_per_script_in_its_format(): void
    {
        $this->channel('Spain', $this->spain, ['video_format' => 'horizontal']);
        $script = $this->script();
        $planner = app(PublicationPlanner::class);

        $planner->plan($vertical = $this->render($script, 'vertical'));
        $this->assertSame($vertical->id, Publication::query()->sole()->script_video_render_id);

        $planner->plan($horizontal = $this->render($script, 'horizontal'));
        $planner->plan($this->render($script, 'vertical'));
        $this->assertSame($horizontal->id, Publication::query()->sole()->script_video_render_id);

        Publication::query()->update(['status' => 'published']);
        $planner->plan($this->render($script, 'horizontal'));
        $this->assertSame($horizontal->id, Publication::query()->sole()->script_video_render_id);
    }

    public function test_the_text_for_x_fits_and_says_it_is_made_with_ai(): void
    {
        $this->channel('Spain X', $this->spain, ['platform' => 'x']);
        $script = $this->script(['final_title' => str_repeat('Noticia larga ', 18), 'short_description' => str_repeat('a', 200), 'hashtags' => ['#Noticias'], 'metadata' => ['ai_model' => 'modelo-prueba']]);
        app(PublicationPlanner::class)->plan($this->render($script));

        $text = app(PublicationText::class)->for(Publication::query()->sole());

        $this->assertLessThanOrEqual(280, mb_strlen($text));
        $this->assertStringContainsString('generados con IA', $text);
        $this->assertStringContainsString('modelo-prueba', $text);
    }

    public function test_a_person_marks_a_video_as_published(): void
    {
        $this->channel('Spain', $this->spain);
        $script = $this->script();
        app(PublicationPlanner::class)->plan($this->render($script));
        $publication = Publication::query()->sole();
        $this->actingAs($this->createUserWithPermissions(['editor.access']));

        $this->get(route('editor.publications.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Editor/Publications/Index')->where('publications.data.0.can_publish', true));

        $this->put(route('editor.publications.update', $publication), ['status' => 'published', 'published_url' => 'javascript:alert(1)'])
            ->assertSessionHasErrors('published_url');
        $this->put(route('editor.publications.update', $publication), ['status' => 'published', 'published_url' => 'https://x.com/a/1']);
        $this->assertSame('published', $publication->fresh()->status);
        $this->assertNotNull($publication->fresh()->published_at);
    }

    public function test_an_old_or_unapproved_video_cannot_be_published(): void
    {
        $this->channel('Spain', $this->spain);
        $script = $this->script();
        app(PublicationPlanner::class)->plan($this->render($script));
        $publication = Publication::query()->sole();
        $this->actingAs($this->createUserWithPermissions(['editor.access']));

        $script->update(['body' => 'Otro texto.']);
        $this->put(route('editor.publications.update', $publication), ['status' => 'published']);
        $this->assertSame('pending', $publication->fresh()->status);

        $script->update(['body' => 'Texto.']);
        $script->fresh()->withdrawApproval()->save();
        $this->put(route('editor.publications.update', $publication), ['status' => 'published']);
        $this->assertSame('pending', $publication->fresh()->status);
    }

    public function test_channels_are_created_changed_and_deleted(): void
    {
        $this->actingAs($this->createUserWithPermissions(['editor.access']));
        $data = ['name' => 'Spain', 'platform' => 'x', 'location_id' => $this->spain->id, 'video_format' => 'vertical', 'is_active' => true];

        $this->post(route('editor.social-channels.store'), $data)->assertSessionHasNoErrors();
        $channel = SocialChannel::query()->sole();
        $this->put(route('editor.social-channels.update', $channel), [...$data, 'platform' => 'tiktok'])->assertSessionHasNoErrors();
        $this->assertSame('tiktok', $channel->fresh()->platform);
        $this->get(route('editor.social-channels.index'))->assertOk();

        app(PublicationPlanner::class)->plan($this->render($this->script()));
        $this->delete(route('editor.social-channels.destroy', $channel));
        $this->assertSame('skipped', Publication::query()->sole()->status);
        $this->get(route('editor.publications.index', ['status' => 'skipped']))->assertOk();
    }

    private function channel(string $name, Location $location, array $attributes = []): SocialChannel
    {
        return SocialChannel::query()->create(['name' => $name, 'platform' => 'tiktok', 'location_id' => $location->id, ...$attributes]);
    }

    private function script(array $attributes = []): Script
    {
        $run = BulletinPromptRun::factory()->create(['bulletin_type_id' => BulletinType::factory()->create(['location_id' => $this->albacete->id])->id]);

        return Script::factory()->create([
            'bulletin_prompt_run_id' => $run->id,
            'language' => 'es',
            'body' => 'Texto.',
            'review_status' => 'approved',
            'approved_at' => now(),
            ...$attributes,
        ]);
    }

    private function render(Script $script, string $format = 'vertical'): ScriptVideoRender
    {
        $audio = $script->audioRenders()->create([
            'status' => 'completed',
            'provider' => 'piper',
            'source_text' => app(ScriptTextBlocks::class)->spokenText($script),
            'audio_disk' => 'public',
        ]);

        return $script->videoRenders()->create(['script_audio_render_id' => $audio->id, 'format' => $format, 'status' => 'completed', 'video_path' => 'v.mp4']);
    }
}
