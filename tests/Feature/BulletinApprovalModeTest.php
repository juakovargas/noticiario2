<?php

namespace Tests\Feature;

use App\Models\BulletinPromptRun;
use App\Models\BulletinType;
use App\Models\Script;
use App\Models\SourceReference;
use App\Models\User;
use App\Services\Pipelines\BulletinPromptRunPipeline;
use App\Services\PromptGeneration\BulletinPromptRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulletinApprovalModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_scripts_wait_for_approval_by_default(): void
    {
        $script = $this->runPipeline([]);

        $this->assertFalse($script->isApproved());
    }

    public function test_scripts_are_approved_automatically_when_the_bulletin_does_not_require_it(): void
    {
        $script = $this->runPipeline(['requires_approval' => false]);

        $this->assertTrue($script->isApproved());
        $this->assertSame('approved', $script->status);
        $this->assertNull($script->approved_by);
        $this->assertTrue($script->metadata['approved_automatically']);
    }

    public function test_script_with_source_problems_is_not_approved_automatically(): void
    {
        $script = Script::factory()->create(['body' => 'Text.']);
        SourceReference::query()->create(['script_id' => $script->id, 'verification_status' => 'broken']);

        $this->assertFalse($script->approveAutomatically());
        $this->assertFalse($script->fresh()->isApproved());
    }

    public function test_running_again_does_not_approve_a_script_someone_rejected(): void
    {
        $script = $this->runPipeline(['requires_approval' => false]);
        $script->withdrawApproval('rejected')->save();

        app(BulletinPromptRunPipeline::class)->run($script->bulletinPromptRun->fresh());

        $this->assertSame('rejected', $script->fresh()->review_status);
    }

    private function runPipeline(array $attributes): Script
    {
        $type = BulletinType::query()->create([
            'name' => 'Deportes Albacete',
            'slug' => 'deportes-albacete',
            'is_active' => true,
            'output_mode' => 'plain_final_script',
            'prompt_language' => 'es',
            ...$attributes,
        ]);
        $service = app(BulletinPromptRunService::class);
        $run = $service->createFromBulletinType($type, User::factory()->create()->id);
        $service->saveResponse($run, 'El Albacete gana en casa. Eso es todo.');

        $summary = app(BulletinPromptRunPipeline::class)->run(BulletinPromptRun::query()->findOrFail($run->id));
        $this->assertTrue($summary['success'], $summary['message']);

        return Script::query()->findOrFail($summary['script_id']);
    }
}
