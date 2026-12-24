<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Script extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'edition_id',
        'title',
        'final_title',
        'production_name',
        'status',
        'language',
        'intro',
        'body',
        'outro',
        'estimated_duration_seconds',
        'bulletin_prompt_run_id',
        'public_description',
        'short_description',
        'hashtags',
        'social_copy',
        'target_platforms',
        'seo_title',
        'seo_description',
        'approved_at',
        'approved_by',
        'metadata',
        'review_status',
        'production_status',
        'ready_for_production_at',
        'ready_for_production_by',
        'review_notes',
        'fact_check_notes',
        'reviewed_by',
        'reviewed_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'ready_for_production_at' => 'datetime',
            'metadata' => 'array',
            'hashtags' => 'array',
            'target_platforms' => 'array',
        ];
    }

    /** Production statuses that only make sense once the text has been approved. */
    public const APPROVAL_REQUIRED_PRODUCTION_STATUSES = [
        'approved',
        'ready_for_production',
        'in_audio',
        'in_video',
        'ready_to_publish',
        'published',
    ];

    public function isApproved(): bool
    {
        return $this->review_status === 'approved' && $this->approved_at !== null;
    }

    /**
     * Every review item must be checked and no source may be missing, broken or rejected.
     */
    public function reviewIsComplete(): bool
    {
        return $this->reviewItems()->exists()
            && ! $this->reviewItems()->whereNotIn('verification_status', ['verified', 'not_applicable'])->exists()
            && ! $this->sourceReferences()->whereIn('verification_status', ['missing', 'broken', 'rejected'])->exists();
    }

    /**
     * Approve without a reviewer, for bulletins that no longer ask for approval.
     * Empty scripts and scripts with source problems still wait for a person.
     */
    public function approveAutomatically(): bool
    {
        $hasBlockingSources = $this->sourceReferences()
            ->whereIn('verification_status', ['missing', 'broken', 'rejected'])
            ->exists();

        if (blank($this->body) || $hasBlockingSources) {
            return false;
        }

        return $this->update([
            'status' => 'approved',
            'review_status' => 'approved',
            'approved_at' => now(),
            'approved_by' => null,
            'metadata' => [...($this->metadata ?? []), 'approved_automatically' => true],
        ]);
    }

    /**
     * Fill the attributes that take an approved script back to review. The caller saves the model.
     */
    public function withdrawApproval(string $reviewStatus = 'pending'): static
    {
        $metadata = $this->metadata;
        unset($metadata['approved_automatically']);

        return $this->fill([
            'metadata' => $metadata,
            'status' => $this->status === 'approved' ? 'review' : $this->status,
            'review_status' => $reviewStatus,
            'approved_at' => null,
            'approved_by' => null,
            'ready_for_production_at' => null,
            'ready_for_production_by' => null,
            'production_status' => in_array($this->production_status, self::APPROVAL_REQUIRED_PRODUCTION_STATUSES, true)
                ? 'draft'
                : $this->production_status,
        ]);
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class);
    }


    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function reviewItems(): HasMany
    {
        return $this->hasMany(ScriptReviewItem::class)->orderBy('sort_order');
    }

    public function bulletinPromptRun(): BelongsTo
    {
        return $this->belongsTo(BulletinPromptRun::class, 'bulletin_prompt_run_id');
    }

    public function readyForProductionBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ready_for_production_by');
    }

    public function editorialScheduleRuns(): HasMany
    {
        return $this->hasMany(EditorialScheduleRun::class);
    }

    public function bulletinPromptRuns(): HasMany
    {
        return $this->hasMany(BulletinPromptRun::class);
    }

    public function sourceReferences(): HasMany
    {
        return $this->hasMany(SourceReference::class);
    }

    public function audioRenders(): HasMany
    {
        return $this->hasMany(ScriptAudioRender::class);
    }

    public function videoRenders(): HasMany
    {
        return $this->hasMany(ScriptVideoRender::class);
    }

    public function bulletinType(): BelongsTo
    {
        return $this->belongsTo(BulletinType::class);
    }
}
