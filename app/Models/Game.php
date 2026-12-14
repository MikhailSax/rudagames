<?php

namespace App\Models;

use App\Services\RegistrationNotifications\DeliverRegistrations;
use App\Services\TeamSegmentation\RefreshTeams;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** @property array{id: string, body: string}|null $notice_draft */
class Game extends Model
{
    use HasFactory;

    private const DURATION_MINUTES = 210;

    private array $segmentTeamsBeforeDelete = [];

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
        'deleted_at' => 'datetime',
        'cost' => 'decimal:2',
        'actual_revenue' => 'decimal:2',
        'manual_revenue' => 'decimal:2',
        'unverified_revenue' => 'decimal:2',
        'actual_expenses' => 'decimal:2',
        'report_ready_at' => 'datetime',
        'notice_draft' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function (Game $game): void {
            if (! $game->isDirty(['cancelled_at', 'played_at', 'venue_id', 'venue'])) {
                return;
            }

            if ($game->cancelled_at !== null) {
                $body = 'Игра «'.$game->name.'» '.$game->localStart()->format('d.m.Y в H:i').' отменена.';
            } else {
                $changes = [];
                if ($game->isDirty('played_at')) {
                    $changes[] = 'Прежнее время — '.$game->getOriginal('played_at')->format('d.m.Y в H:i')
                        .'. Новое время — '.$game->localStart()->format('d.m.Y в H:i').'.';
                }
                if ($game->isDirty(['venue_id', 'venue'])) {
                    $oldVenue = $game->getOriginal('venue');
                    $oldVenueId = $game->getOriginal('venue_id');
                    $newVenue = $game->venueRecord()->first()->name ?? $game->venue;
                    if ($oldVenueId !== null) {
                        $oldVenue = Venue::query()->whereKey($oldVenueId)->first()->name ?? $oldVenue;
                    }
                    $changes[] = 'Прежняя площадка — '.($oldVenue ?: 'уточняется')
                        .'. Новая площадка — '.($newVenue ?: 'уточняется').'.';
                }
                $body = $changes === [] ? null : 'Изменения по игре «'.$game->name.'».'."\n".implode("\n", $changes);
            }

            $game->notice_draft = $body === null ? null : ['id' => (string) Str::uuid(), 'body' => $body];
        });

        static::updated(function (Game $game): void {
            if ($game->wasChanged(['cancelled_at', 'played_at'])) {
                app(DeliverRegistrations::class)->rescheduleReminders($game);
            }

            if ($game->wasChanged(['cancelled_at', 'deleted_at', 'played_at'])) {
                $segments = app(RefreshTeams::class);
                $segments->afterCommit($segments->gameTeams($game));
            }
        });

        static::deleting(function (Game $game): void {
            $game->segmentTeamsBeforeDelete = app(RefreshTeams::class)->gameTeams($game);
        });
        static::deleted(fn (Game $game) => app(RefreshTeams::class)->afterCommit($game->segmentTeamsBeforeDelete));
    }

    /** @param array<string, mixed> $attributes */
    public function updateSchedule(array $attributes, ?string $expectedStart): void
    {
        DB::transaction(function () use ($attributes, $expectedStart): void {
            $game = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($game->played_at->toDateTimeString() !== $expectedStart) {
                throw ValidationException::withMessages([
                    'played_at' => 'Дата игры уже изменена. Откройте форму заново и проверьте текущее время.',
                ]);
            }

            $game->update($attributes);
        }, attempts: 3);
    }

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
    public function scopeNotDeleted(Builder $query): void
    {
        $query->whereNull('games.deleted_at');
    }

    public static function latestCompletedStart(?CarbonInterface $now = null): string
    {
        return ($now ?? now())->avoidMutation()->setTimezone(config('games.timezone'))
            ->subMinutes(self::DURATION_MINUTES)->toDateTimeString();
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
        return $this->deleted_at === null && $this->cancelled_at === null && $this->isUpcoming();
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

    /** @return HasMany<GameParticipation, $this> */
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

    /** @return HasMany<Income, $this> */
    public function incomes(): HasMany
    {
        return $this->hasMany(Income::class);
    }

    /** Выручка игры складывается из билетов (участия из Руды) и доп. доходов по игре. */
    public function hasItemizedRevenue(): bool
    {
        return (isset($this->participations_count) ? $this->participations_count > 0 : $this->participations()->exists())
            || ($this->incomes_exists ?? $this->incomes()->exists());
    }

    public function hasUnverifiedRevenue(): bool
    {
        return $this->unverified_revenue !== null && $this->manual_revenue === null && ! $this->hasItemizedRevenue();
    }

    /** Recalculate while holding the game lock in the transaction that changed the items. */
    public function syncRevenueFromItems(): void
    {
        $tickets = $this->participations()->lockForUpdate()->pluck('revenue');
        $incomes = $this->incomes()->lockForUpdate()->pluck('amount');
        $this->update(['actual_revenue' => $tickets->isNotEmpty() || $incomes->isNotEmpty()
            ? $tickets->sum() + $incomes->sum()
            : ($this->manual_revenue ?? $this->unverified_revenue)]);
    }

    public function saveFinances(?string $revenue, ?string $expenses): void
    {
        DB::transaction(function () use ($revenue, $expenses): void {
            $game = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($revenue !== null && ! $game->hasItemizedRevenue()) {
                $game->forceFill(['manual_revenue' => $revenue, 'actual_revenue' => $revenue, 'unverified_revenue' => null]);
            }
            if ($expenses !== null && ! $game->expenses()->exists()) {
                $game->actual_expenses = $expenses;
            }
            $game->save();
        }, attempts: 3);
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
