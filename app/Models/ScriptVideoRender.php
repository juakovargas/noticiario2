<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScriptVideoRender extends Model
{
    public const FORMATS = ['vertical', 'horizontal'];

    protected $attributes = [
        'status' => 'pending',
        'format' => 'vertical',
        'video_disk' => 'public',
    ];

    protected $fillable = [
        'script_id',
        'script_audio_render_id',
        'status',
        'format',
        'video_path',
        'video_disk',
        'duration_seconds',
        'images',
        'error_message',
        'requested_by',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'images' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function script(): BelongsTo
    {
        return $this->belongsTo(Script::class);
    }

    public function audioRender(): BelongsTo
    {
        return $this->belongsTo(ScriptAudioRender::class, 'script_audio_render_id');
    }
}
