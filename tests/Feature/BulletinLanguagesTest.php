<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\BulletinPromptRun;
use App\Models\BulletinType;
use App\Models\EditorialSchedule;
use App\Models\EditorialScheduleRun;
use App\Models\Language;
use App\Models\NewsItem;
use App\Models\Script;
use App\Services\Audio\PiperTextToSpeechService;
use App\Services\PromptGeneration\BulletinPromptRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class BulletinLanguagesTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private Language $spanish;

    private Language $french;

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['OPENAI_API_KEY'] = $_SERVER['OPENAI_API_KEY'] = 'test';
        putenv('OPENAI_API_KEY=test');
        $this->spanish = Language::query()->firstOrCreate(['code' => 'es'], ['name' => 'Spanish', 'is_active' => true]);
        $this->french = Language::query()->firstOrCreate(['code' => 'fr'], ['name' => 'French', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        putenv('OPENAI_API_KEY');
        unset($_ENV['OPENAI_API_KEY'], $_SERVER['OPENAI_API_KEY']);

        parent::tearDown();
    }

    public function test_a_due_bulletin_makes_one_script_per_language_from_the_same_news(): void
    {
        $this->answerInTheRequestedLanguage();
        $this->runDueBulletin();

        $scripts = Script::query()->pluck('body', 'language');
        $this->assertSame('Gana el Albacete.', $scripts['es']);
        $this->assertSame('Albacete gagne.', $scripts['fr']);

        // The execution keeps showing the main language.
        $execution = EditorialScheduleRun::query()->sole();
        $this->assertSame('es', $execution->script->language);
        $this->assertSame('Gana el Albacete.', $execution->ai_response_text);
        $this->assertCount(2, BulletinPromptRun::query()->where('editorial_schedule_run_id', $execution->id)->get()
            ->filter(fn (BulletinPromptRun $run): bool => data_get($run->metadata, 'news_items.0.title') === 'Albacete wins'));
    }

    public function test_a_language_that_fails_does_not_stop_the_main_one(): void
    {
        $this->answerInTheRequestedLanguage(frenchStatus: 500);
        $this->runDueBulletin();

        $this->assertSame(['es'], Script::query()->pluck('language')->all());
        $this->assertSame('script_created', EditorialScheduleRun::query()->sole()->status);
        $this->assertSame('failed_permanent', BulletinPromptRun::query()->where('language_id', $this->french->id)->sole()->pipeline_status);
    }

    public function test_disabled_languages_are_left_out(): void
    {
        $this->french->update(['is_active' => false]);
        $this->answerInTheRequestedLanguage();
        $this->runDueBulletin();

        $this->assertSame(['es'], Script::query()->pluck('language')->all());
    }

    public function test_the_structured_prompt_says_the_language(): void
    {
        $type = $this->bulletin(['output_mode' => 'structured_script', 'prompt_language' => 'es']);
        $service = app(BulletinPromptRunService::class);

        $this->assertStringContainsString('todos los campos en French', $service->generatePrompt($service->createFromBulletinType($type, language: $this->french)));
        $this->assertStringContainsString('todos los campos en Spanish', $service->generatePrompt($service->createFromBulletinType($type)));
    }

    public function test_the_form_saves_the_languages(): void
    {
        $this->actingAs($this->createUserWithPermissions(['editor.access', 'bulletin_types.create', 'bulletin_types.update', 'bulletin_types.view']));

        $this->post(route('editor.bulletin-types.store'), [
            'name' => 'Albacete',
            'is_active' => false,
            'language_id' => $this->spanish->id,
            'additional_language_ids' => [$this->spanish->id, $this->french->id],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $type = BulletinType::query()->sole();
        $this->assertSame(['es', 'fr'], $type->allLanguages()->pluck('code')->all());

        $this->put(route('editor.bulletin-types.update', $type), [
            'name' => 'Albacete',
            'is_active' => false,
            'language_id' => $this->spanish->id,
            'additional_language_ids' => [],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['es'], $type->fresh()->allLanguages()->pluck('code')->all());
    }

    public function test_piper_never_reads_a_text_with_a_voice_of_another_language(): void
    {
        config(['services.piper.model_path' => '/v/es_ES-davefx-medium.onnx', 'services.piper.models' => ['fr' => '/v/siwis.onnx']]);
        $piper = app(PiperTextToSpeechService::class);

        $this->assertSame('/v/es_ES-davefx-medium.onnx', $piper->modelFor('es'));
        $this->assertSame('/v/siwis.onnx', $piper->modelFor('fr'));
        $this->assertNull($piper->modelFor('en'));
    }

    private function answerInTheRequestedLanguage(int $frenchStatus = 200): void
    {
        Http::fake(function (Request $request) use ($frenchStatus) {
            $isFrench = str_contains($request->body(), 'guion en French');

            return Http::response([
                'choices' => [['message' => ['content' => $isFrench ? 'Albacete gagne.' : 'Gana el Albacete.'], 'finish_reason' => 'stop']],
                'model' => 'gpt-test',
            ], $isFrench ? $frenchStatus : 200);
        });
    }

    private function bulletin(array $attributes = []): BulletinType
    {
        $type = BulletinType::factory()->create([
            'preferred_ai_provider_id' => AiProvider::factory()->create()->id,
            'language_id' => $this->spanish->id,
            ...$attributes,
        ]);
        $type->additionalLanguages()->sync([$this->french->id]);

        return $type;
    }

    private function runDueBulletin(): void
    {
        NewsItem::factory()->create(['title' => 'Albacete wins', 'status' => 'collected', 'published_at' => now()->subHour(), 'news_source_id' => null]);
        EditorialSchedule::factory()->create([
            'bulletin_type_id' => $this->bulletin()->id,
            'is_active' => true,
            'run_frequency' => 'daily',
            'auto_create_prompt_run' => true,
            'auto_generate_prompt' => true,
            'auto_run_pipeline' => true,
            'auto_generate_ai_response' => true,
            'next_run_at' => now()->subMinute(),
        ]);

        $this->artisan('noticiario:create-due-runs')->assertSuccessful();
    }
}
