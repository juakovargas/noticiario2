<?php

namespace Tests\Feature;

use App\Models\Script;
use App\Models\ScriptReviewItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class ScriptReviewWorkflowTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_editor_can_access_script_review_page(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create();

        $this->actingAs($editor)
            ->get(route('editor.scripts.review', $script))
            ->assertOk();
    }

    public function test_viewer_cannot_access_script_review_page(): void
    {
        $viewer = $this->createUserWithPermissions(['viewer.access', 'viewer.dashboard.view']);
        $script = Script::factory()->create();

        $this->actingAs($viewer)
            ->get(route('editor.scripts.review', $script))
            ->assertForbidden();
    }

    public function test_user_without_editor_access_cannot_access_script_review_routes(): void
    {
        $user = $this->createUserWithPermissions([]);
        $script = Script::factory()->create();

        $this->actingAs($user)
            ->post(route('editor.scripts.review.mark-in-review', $script))
            ->assertForbidden();
    }

    public function test_editor_can_generate_review_items_for_a_script_and_does_not_duplicate_on_second_generation(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create([
            'intro' => 'Intro text',
            'body' => "Block one\n\nBlock two",
            'outro' => 'Outro text',
        ]);

        $this->actingAs($editor)->post(route('editor.scripts.review.generate-items', $script))->assertRedirect();
        $firstCount = ScriptReviewItem::query()->where('script_id', $script->id)->count();

        $this->actingAs($editor)->post(route('editor.scripts.review.generate-items', $script))->assertRedirect();
        $secondCount = ScriptReviewItem::query()->where('script_id', $script->id)->count();

        $this->assertGreaterThanOrEqual(3, $firstCount);
        $this->assertSame($firstCount, $secondCount);
    }

    public function test_intro_body_outro_create_expected_review_items(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create([
            'intro' => 'Intro line',
            'body' => "One\n\nTwo",
            'outro' => 'Outro line',
        ]);

        $this->actingAs($editor)->post(route('editor.scripts.review.generate-items', $script))->assertRedirect();

        $this->assertDatabaseHas('script_review_items', ['script_id' => $script->id, 'type' => 'intro']);
        $this->assertDatabaseHas('script_review_items', ['script_id' => $script->id, 'type' => 'outro']);
        $this->assertDatabaseHas('script_review_items', ['script_id' => $script->id, 'type' => 'script_block']);
    }

    public function test_unstructured_body_creates_at_least_one_review_item(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create(['intro' => null, 'body' => 'Single block body', 'outro' => null]);

        $this->actingAs($editor)->post(route('editor.scripts.review.generate-items', $script))->assertRedirect();

        $this->assertGreaterThanOrEqual(1, ScriptReviewItem::query()->where('script_id', $script->id)->count());
    }

    public function test_editor_can_update_review_item_fields(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create();
        $item = ScriptReviewItem::query()->create(['script_id' => $script->id, 'title' => 'Item']);

        $this->actingAs($editor)
            ->put(route('editor.scripts.review-items.update', [$script, $item]), [
                'verification_status' => 'needs_changes',
                'verification_notes' => 'Need rewrite',
                'required_action' => 'rewrite',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('script_review_items', [
            'id' => $item->id,
            'verification_status' => 'needs_changes',
            'verification_notes' => 'Need rewrite',
            'required_action' => 'rewrite',
        ]);
    }

    public function test_item_must_belong_to_script(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $scriptA = Script::factory()->create();
        $scriptB = Script::factory()->create();
        $item = ScriptReviewItem::query()->create(['script_id' => $scriptB->id, 'title' => 'Wrong owner']);

        $this->actingAs($editor)
            ->put(route('editor.scripts.review-items.update', [$scriptA, $item]), [
                'verification_status' => 'verified',
            ])
            ->assertNotFound();
    }

    public function test_editor_can_mark_script_in_review(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create(['review_status' => 'pending']);

        $this->actingAs($editor)->post(route('editor.scripts.review.mark-in-review', $script))->assertRedirect();

        $script->refresh();
        $this->assertSame('in_review', $script->review_status);
        $this->assertNotNull($script->reviewed_by);
        $this->assertNotNull($script->reviewed_at);
    }

    public function test_editor_can_mark_script_verified_when_items_are_verified(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create(['review_status' => 'in_review']);
        ScriptReviewItem::query()->create(['script_id' => $script->id, 'verification_status' => 'verified']);

        $this->actingAs($editor)->post(route('editor.scripts.review.mark-verified', $script))->assertRedirect();

        $this->assertDatabaseHas('scripts', ['id' => $script->id, 'review_status' => 'verified']);
    }

    public function test_editor_cannot_approve_script_with_unresolved_review_issues(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create(['review_status' => 'in_review']);
        ScriptReviewItem::query()->create(['script_id' => $script->id, 'verification_status' => 'needs_source']);

        $this->actingAs($editor)->post(route('editor.scripts.review.approve', $script))->assertRedirect();

        $this->assertDatabaseMissing('scripts', ['id' => $script->id, 'review_status' => 'approved']);
    }

    public function test_editor_can_approve_verified_script_and_sets_approval_fields(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create(['review_status' => 'verified']);
        ScriptReviewItem::query()->create(['script_id' => $script->id, 'verification_status' => 'verified']);

        $this->actingAs($editor)->post(route('editor.scripts.review.approve', $script))->assertRedirect();

        $script->refresh();
        $this->assertSame('approved', $script->review_status);
        $this->assertSame('approved', $script->status);
        $this->assertNotNull($script->approved_by);
        $this->assertNotNull($script->approved_at);
    }

    public function test_editor_can_reject_script_with_rejection_reason_and_sets_rejection_fields(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create(['review_status' => 'in_review']);

        $this->actingAs($editor)
            ->post(route('editor.scripts.review.reject', $script), ['rejection_reason' => 'Missing key source'])
            ->assertRedirect();

        $script->refresh();
        $this->assertSame('rejected', $script->review_status);
        $this->assertSame('rejected', $script->status);
        $this->assertSame('Missing key source', $script->rejection_reason);
        $this->assertNotNull($script->rejected_by);
        $this->assertNotNull($script->rejected_at);
    }

    public function test_rejecting_without_reason_fails_validation(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        $script = Script::factory()->create(['review_status' => 'in_review']);

        $this->actingAs($editor)
            ->from(route('editor.scripts.review', $script))
            ->post(route('editor.scripts.review.reject', $script), ['rejection_reason' => ''])
            ->assertRedirect(route('editor.scripts.review', $script))
            ->assertSessionHasErrors('rejection_reason');
    }

    public function test_dashboard_contains_scripts_needing_review_buckets(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access', 'editor.dashboard.view']);
        Script::factory()->create(['review_status' => 'needs_sources']);

        $this->actingAs($editor)
            ->get(route('editor.dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('stats.scriptsPendingReview')
                ->has('stats.scriptsNeedingSources')
                ->has('stats.scriptsApprovedToday')
                ->has('scriptsNeedingReview')
                ->has('readyToApprove')
            );
    }

    public function test_demo_seeders_create_review_scripts_and_items_without_duplicates(): void
    {
        $this->seed([\Database\Seeders\RolesAndPermissionsSeeder::class, \Database\Seeders\DemoEditorialSeeder::class]);

        $this->assertDatabaseHas('scripts', ['review_status' => 'pending']);
        $this->assertDatabaseHas('scripts', ['review_status' => 'in_review']);
        $this->assertDatabaseHas('scripts', ['review_status' => 'verified']);

        $count = ScriptReviewItem::query()->count();

        $this->seed([\Database\Seeders\RolesAndPermissionsSeeder::class, \Database\Seeders\DemoEditorialSeeder::class]);

        $this->assertSame($count, ScriptReviewItem::query()->count());
    }

    public function test_script_without_review_items_cannot_be_verified_or_approved(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access']);
        $script = Script::factory()->create(['review_status' => 'verified']);

        foreach (['mark-verified', 'approve'] as $action) {
            $this->actingAs($editor)
                ->post(route('editor.scripts.review.'.$action, $script))
                ->assertSessionHas('error', 'Generate and check the review items before approving this script.');
        }

        $this->assertFalse($script->fresh()->isApproved());
    }

    public function test_script_with_pending_items_cannot_be_marked_verified(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access']);
        $script = Script::factory()->create(['review_status' => 'in_review']);
        ScriptReviewItem::query()->create(['script_id' => $script->id, 'verification_status' => 'pending']);

        $this->actingAs($editor)->post(route('editor.scripts.review.mark-verified', $script))->assertSessionHas('error');

        $this->assertSame('in_review', $script->fresh()->review_status);
    }

    public function test_approval_cannot_be_set_from_the_notes_or_edit_forms(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access']);
        $script = Script::factory()->create(['review_status' => 'in_review', 'status' => 'review']);

        $this->actingAs($editor)
            ->put(route('editor.scripts.review.update', $script), ['review_status' => 'approved'])
            ->assertSessionHas('error');
        $this->actingAs($editor)
            ->put(route('editor.scripts.update', $script), ['title' => 'New', 'status' => 'approved'])
            ->assertSessionHasErrors('status');
        $this->actingAs($editor)
            ->put(route('editor.scripts.update', $script), ['title' => 'New', 'status' => 'review', 'approved_at' => now()->toDateTimeString()])
            ->assertSessionHasNoErrors();

        $script->refresh();
        $this->assertSame('New', $script->title);
        $this->assertSame('in_review', $script->review_status);
        $this->assertNull($script->approved_at);
    }

    public function test_editing_approved_text_withdraws_approval_and_only_reopens_changed_items(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access']);
        $script = $this->approvedScript($editor);

        $this->actingAs($editor)
            ->put(route('editor.scripts.update', $script), [
                'title' => $script->title,
                'status' => 'approved',
                'intro' => $script->intro,
                'body' => "[First]\nFirst story.\n\n[Second]\nSecond story, corrected.",
                'outro' => $script->outro,
            ])
            ->assertSessionHasNoErrors();

        $script->refresh();
        $this->assertFalse($script->isApproved());
        $this->assertSame('review', $script->status);
        $this->assertSame('draft', $script->production_status);
        $this->assertNull($script->ready_for_production_at);
        $this->assertSame([
            ['Intro', 'Hello.', 'verified'],
            ['First', 'First story.', 'verified'],
            ['Second', 'Second story, corrected.', 'pending'],
            ['Outro', 'Bye.', 'verified'],
        ], $script->reviewItems()->get()->map(fn (ScriptReviewItem $item) => [$item->title, $item->content, $item->verification_status])->all());
    }

    public function test_changing_only_the_title_keeps_the_approval(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access']);
        $script = $this->approvedScript($editor);

        $this->actingAs($editor)
            ->put(route('editor.scripts.update', $script), [
                'title' => 'Better title',
                'status' => 'approved',
                'intro' => $script->intro,
                'body' => $script->body,
                'outro' => $script->outro,
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue($script->fresh()->isApproved());
    }

    public function test_items_generated_after_an_edit_describe_the_edited_text(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access']);
        $script = Script::factory()->create([
            'body' => "[First]\nOld text.",
            'metadata' => ['parsed_response' => ['items' => [['headline' => 'First', 'script' => 'Old text.']]]],
        ]);

        $this->actingAs($editor)->put(route('editor.scripts.update', $script), [
            'title' => $script->title, 'status' => 'draft', 'body' => "[First]\nNew text.",
        ])->assertSessionHasNoErrors();
        $this->actingAs($editor)->post(route('editor.scripts.review.generate-items', $script));

        $this->assertSame(['New text.'], $script->reviewItems()->pluck('content')->all());
    }

    public function test_reopening_an_item_withdraws_approval(): void
    {
        $editor = $this->createUserWithPermissions(['editor.access']);
        $script = $this->approvedScript($editor);

        $this->actingAs($editor)->put(
            route('editor.scripts.review-items.update', [$script, $script->reviewItems()->first()]),
            ['verification_status' => 'needs_changes']
        );

        $this->assertFalse($script->fresh()->isApproved());
        $this->assertSame('in_review', $script->fresh()->review_status);
    }

    private function approvedScript(\App\Models\User $editor): Script
    {
        $script = Script::factory()->create([
            'intro' => 'Hello.',
            'body' => "[First]\nFirst story.\n\n[Second]\nSecond story.",
            'outro' => 'Bye.',
            'metadata' => ['parsed_response' => ['items' => [
                ['headline' => 'First', 'script' => 'First story.'],
                ['headline' => 'Second', 'script' => 'Second story.'],
            ]]],
        ]);

        $this->actingAs($editor)->post(route('editor.scripts.review.generate-items', $script));
        $script->reviewItems()->update(['verification_status' => 'verified']);
        $this->actingAs($editor)->post(route('editor.scripts.review.approve', $script));
        $script->refresh()->update(['production_status' => 'ready_for_production', 'ready_for_production_at' => now()]);
        $this->assertTrue($script->isApproved());

        return $script;
    }
}
