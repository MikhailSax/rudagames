<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Venue extends Model
{
    protected $fillable = ['name', 'address'];

    /** @return HasMany<Game, $this> */
    public function games(): HasMany
    {
        return $this->hasMany(Game::class);
    }

    public static function matchName(?string $name): ?self
    {
        if ($name === null) {
            return null;
        }

        $matches = self::query()->where('name', $name)->get()
            ->filter(fn (self $venue): bool => $venue->name === $name);

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
