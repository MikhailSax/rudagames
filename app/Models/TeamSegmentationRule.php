<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TeamSegmentationRule extends Model
{
    public const DEFAULTS = [
        'developing_games' => 2,
        'regular_games' => 5,
        'core_games' => 15,
        'cooling_days' => 30,
        'dormant_days' => 90,
        'lost_days' => 365,
    ];

    public $timestamps = false;

    protected $fillable = [
        'developing_games', 'regular_games', 'core_games', 'cooling_days', 'dormant_days', 'lost_days',
    ];

    protected $casts = [
        'version' => 'integer',
        'developing_games' => 'integer',
        'regular_games' => 'integer',
        'core_games' => 'integer',
        'cooling_days' => 'integer',
        'dormant_days' => 'integer',
        'lost_days' => 'integer',
        'changed_at' => 'datetime',
    ];

    public static function current(): self
    {
        return self::query()->findOrFail(1);
    }

    public function thresholds(): array
    {
        return $this->only(array_keys(self::DEFAULTS));
    }
}
