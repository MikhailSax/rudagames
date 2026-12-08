<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Game extends Model
{
    use HasFactory;

    protected $fillable = [
        'ruda_event_day_id',
        'ruda_event_record_id',
        'product_id',
        'category_id',
        'name',
        'played_at',
        'venue',
        'venue_id',
        'cancelled_at',
        'cancellation_reason',
        'cost',
        'actual_revenue',
        'actual_expenses',
    ];

    protected $casts = [
        'played_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'cost' => 'decimal:2',
        'actual_revenue' => 'decimal:2',
        'actual_expenses' => 'decimal:2',
        'report_ready_at' => 'datetime',
    ];

    /** @return BelongsTo<Venue, $this> */
    public function venueRecord(): BelongsTo
    {
        return $this->belongsTo(Venue::class, 'venue_id');
    }

    public function venueName(): ?string
    {
        $name = trim((string) $this->venue);

        return $this->venueRecord->name ?? ($name !== '' ? $name : null);
    }

    /** @return HasMany<GameRegistration, $this> */
    public function websiteRegistrations(): HasMany
    {
        return $this->hasMany(GameRegistration::class);
    }

    /** @return HasMany<GameRegistration, $this> */
    public function activeWebsiteRegistrations(): HasMany
    {
        return $this->websiteRegistrations()->whereNull('cancelled_at');
    }

    /** @return HasMany<RudaRegistration, $this> */
    public function rudaRegistrations(): HasMany
    {
        return $this->hasMany(RudaRegistration::class);
    }

    public function removeFromSchedule(bool $removedFromRuda = false): bool
    {
        return DB::transaction(function () use ($removedFromRuda): bool {
            $game = self::query()->lockForUpdate()->find($this->id);
            if ($game === null) {
                return false;
            }

            if ($game->websiteRegistrations()->exists()) {
                if ($game->cancelled_at === null) {
                    $game->update([
                        'cancelled_at' => now(),
                        'cancellation_reason' => $removedFromRuda ? 'ruda' : 'organizer',
                    ]);
                }

                return false;
            }

            if ($removedFromRuda && $game->participations()->exists()) {
                return false;
            }

            return (bool) $game->delete();
        });
    }

    public function localStart(): CarbonInterface
    {
        return $this->played_at->copy()->shiftTimezone(config('games.timezone'));
    }

    /** @param Builder<Game> $query */
    public function scopeUpcoming(Builder $query): void
    {
        $query->where('played_at', '>', self::localNowForStorage());
    }

    /** @param Builder<Game> $query */
    public function scopePast(Builder $query): void
    {
        $query->where('played_at', '<=', self::localNowForStorage());
    }

    public function isUpcoming(): bool
    {
        return $this->played_at->format('Y-m-d H:i:s') > self::localNowForStorage();
    }

    public function isOpenForRegistration(): bool
    {
        return $this->cancelled_at === null && $this->isUpcoming();
    }

    private static function localNowForStorage(): string
    {
        // played_at хранит местные часы площадки без смещения.
        return now(config('games.timezone'))->format('Y-m-d H:i:s');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(GameCategory::class, 'category_id');
    }

    public function participations(): HasMany
    {
        return $this->hasMany(GameParticipation::class);
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'game_participations')
            ->withPivot(['team_name_at_time', 'players_count', 'revenue'])
            ->withTimestamps();
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * Если по игре внесены расходы по статьям, actual_expenses = их сумма.
     * Последнюю статью удалили — сбрасываем в null, чтобы не осталась старая сумма.
     */
    public function syncExpensesFromItems(): void
    {
        $hasItems = $this->expenses()->exists();

        $this->update(['actual_expenses' => $hasItems ? $this->expenses()->sum('amount') : null]);
    }

    public function incomes(): HasMany
    {
        return $this->hasMany(Income::class);
    }

    /** Выручка игры складывается из билетов (участия из Руды) и доп. доходов по игре. */
    public function hasItemizedRevenue(): bool
    {
        return $this->participations()->exists() || $this->incomes()->exists();
    }

    /**
     * actual_revenue = билеты (сумма выручки команд) + доходы, привязанные к игре.
     * Если ни того, ни другого нет — оставляем то, что внесено вручную.
     */
    public function syncRevenueFromItems(): void
    {
        if (! $this->hasItemizedRevenue()) {
            return;
        }

        $this->update([
            'actual_revenue' => (float) $this->participations()->sum('revenue') + (float) $this->incomes()->sum('amount'),
        ]);
    }

    // Модуль 2: прибыль после ручного внесения выручки/расходов
    public function getProfitAttribute(): ?float
    {
        if ($this->actual_revenue === null || $this->actual_expenses === null) {
            return null;
        }

        return (float) $this->actual_revenue - (float) $this->actual_expenses;
    }
}
