<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamDeletionRequest extends Model
{
    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    protected $fillable = ['decision'];

    protected $casts = ['reviewed_at' => 'datetime'];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function scopePending(Builder $query): void
    {
        $query->whereNull('decision');
    }
}
