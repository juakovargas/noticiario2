<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A video that has to go, or has gone, to a channel.
 */
class Publication extends Model
{
    public const STATUSES = ['pending', 'published', 'skipped'];

    protected $attributes = ['status' => 'pending'];

    protected $fillable = ['script_id', 'social_channel_id', 'script_video_render_id', 'status', 'published_url', 'published_at', 'published_by'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    public function script(): BelongsTo
    {
        return $this->belongsTo(Script::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(SocialChannel::class, 'social_channel_id')->withTrashed();
    }

    public function videoRender(): BelongsTo
    {
        return $this->belongsTo(ScriptVideoRender::class, 'script_video_render_id');
    }
}
