<?php

namespace Tests\Feature;

use App\Jobs\GenerateScriptVideoJob;
use App\Models\Script;
use App\Models\ScriptAudioRender;
use App\Services\Scripts\AiDisclosure;
use App\Services\Scripts\ScriptTextBlocks;
use App\Services\Video\CommonsImageFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class ScriptVideoRenderTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_video_needs_an_approved_script_and_up_to_date_audio(): void
    {
        Queue::fake();
        $editor = $this->createUserWithPermissions(['editor.access']);
        $script = Script::factory()->create(['body' => 'Hello.']);
        $request = fn () => $this->actingAs($editor)->post(route('editor.scripts.video-renders.store', $script), ['format' => 'vertical']);

        $request()->assertSessionHas('error', 'Approve the script before generating the video.');

        $script->update(['review_status' => 'approved', 'approved_at' => now()]);
        $request()->assertSessionHas('error', 'Generate the audio before the video.');

        $this->audio($script, 'Old text.');
        $request()->assertSessionHas('error', 'The text changed after the audio was made. Generate the audio again.');
        Queue::assertNothingPushed();

        $this->audio($script, 'Hello.');
        $request()->assertSessionHas('success', 'The video is being generated.');
        Queue::assertPushed(GenerateScriptVideoJob::class);
    }

    public function test_headline_labels_are_not_read_aloud(): void
    {
        $script = Script::factory()->create(['intro' => 'Hi.', 'body' => "[First]\nStory one.\n\n[Second]\nStory two."]);

        $this->assertSame("Hi.\n\nStory one.\n\nStory two.", app(ScriptTextBlocks::class)->spokenText($script));
    }

    public function test_disclosure_names_the_models_in_the_language_of_the_script(): void
    {
        $script = Script::factory()->create(['language' => 'es', 'metadata' => ['ai_model' => 'gemini-test']]);
        $audio = $this->audio($script, 'x');

        $disclosure = app(AiDisclosure::class)->for($script, $audio);

        $this->assertSame('Guion, voz y vídeo generados con IA', $disclosure['notice']);
        $this->assertSame(['Guion: gemini-test', 'Voz: ElevenLabs model-x'], $disclosure['credits']);
    }

    public function test_it_renders_a_playable_video_as_long_as_the_audio_plus_credits(): void
    {
        if (! (new ExecutableFinder)->find('ffmpeg') || ! (new ExecutableFinder)->find('ffprobe')) {
            $this->markTestSkipped('ffmpeg is not installed.');
        }

        Storage::fake('public');
        $script = Script::factory()->create(['language' => 'es', 'intro' => 'Hola.', 'body' => "[Titular]\nUna noticia con eñes y acentos.", 'review_status' => 'approved', 'approved_at' => now()]);
        $path = Storage::disk('public')->path('tone.mp3');
        Process::run(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'sine=duration=2', $path])->throw();
        $audio = $this->audio($script, 'x', 'tone.mp3');
        $render = $script->videoRenders()->create(['script_audio_render_id' => $audio->id, 'format' => 'vertical']);
        $script->update(['metadata' => ['parsed_response' => ['items' => [['headline' => 'Titular', 'image_search' => 'city hall']]]]]);
        ob_start();
        imagepng(imagecreatetruecolor(40, 30));
        $photo = ['contents' => ob_get_clean(), 'author' => 'Ana', 'license' => 'CC0', 'page_url' => 'https://commons.wikimedia.org/wiki/File:X'];
        $this->mock(CommonsImageFinder::class)->shouldReceive('find')->andReturnUsing(fn (string $query) => $query === 'city hall' ? $photo : null);

        GenerateScriptVideoJob::dispatchSync($render->id);

        $render->refresh();
        $this->assertSame('completed', $render->status, (string) $render->error_message);
        $this->assertSame(['Ana'], array_column($render->images, 'author'));
        $this->assertEqualsWithDelta(7, $render->duration_seconds, 1);
        $streams = Process::run(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name,width,height', '-of', 'csv=p=0', Storage::disk('public')->path($render->video_path)])->output();
        $this->assertStringContainsString('h264,1080,1920', $streams);
        $this->assertStringContainsString('aac', $streams);
    }

    public function test_missing_audio_file_is_reported_in_the_render(): void
    {
        Storage::fake('public');
        $script = Script::factory()->create(['body' => 'Hello.']);
        $render = $script->videoRenders()->create(['script_audio_render_id' => $this->audio($script, 'Hello.', 'gone.mp3')->id]);

        GenerateScriptVideoJob::dispatchSync($render->id);

        $this->assertSame('failed', $render->fresh()->status);
        $this->assertSame('Audio file not found.', $render->fresh()->error_message);
    }

    private function audio(Script $script, string $text, string $path = 'audio.mp3'): ScriptAudioRender
    {
        return $script->audioRenders()->create([
            'status' => 'completed',
            'provider' => 'elevenlabs',
            'model_id' => 'model-x',
            'source_text' => $text,
            'audio_path' => $path,
            'audio_disk' => 'public',
        ]);
    }
}
