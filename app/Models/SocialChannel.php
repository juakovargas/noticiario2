<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An account of ours in a social network, for one place and, if wanted, one language.
 */
class SocialChannel extends Model
{
    use SoftDeletes;

    public const PLATFORMS = ['x', 'tiktok', 'youtube', 'instagram', 'facebook', 'other'];

    protected $fillable = ['name', 'platform', 'url', 'location_id', 'language_id', 'video_format', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }

    public function publications(): HasMany
    {
        return $this->hasMany(Publication::class);
    }
}
