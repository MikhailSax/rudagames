<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Доход сверх билетов из Руды: по конкретной игре (бар, доп. продажи и т.п.)
 * или вне регулярных игр (выездные мероприятия, спонсорство, гранты).
 * Доходы по игре складываются в её выручку (Game::syncRevenueFromItems).
 */
class Income extends Model
{
    protected $fillable = [
        'income_category_id',
        'game_id',
        'contact_name',
        'contact_phone',
        'social',
        'venue',
        'held_at',
        'is_prepaid',
        'is_completed',
        'amount',
        'received_on',
        'comment',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'received_on' => 'date',
        'held_at' => 'datetime',
        'is_prepaid' => 'boolean',
        'is_completed' => 'boolean',
    ];

    public function save(array $options = []): bool
    {
        return $this->updateWithGameRevenue(fn () => parent::save($options));
    }

    public function delete(): ?bool
    {
        return $this->updateWithGameRevenue(fn () => parent::delete());
    }

    private function updateWithGameRevenue(callable $change): ?bool
    {
        return DB::transaction(function () use ($change): ?bool {
            $originalGame = $this->getRawOriginal('game_id');
            $ids = array_filter([$originalGame, $this->game_id]);
            $games = Game::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();

            if ($this->exists) {
                $current = self::query()->lockForUpdate()->findOrFail($this->id);
                if ($current->game_id !== $originalGame) {
                    throw ValidationException::withMessages(['game_id' => 'Привязка дохода уже изменена. Откройте запись заново.']);
                }
            }

            $changed = $change();
            if ($changed) {
                foreach ($games as $game) {
                    $game->syncRevenueFromItems();
                }
            }

            return $changed;
        });
    }

    /** @return BelongsTo<IncomeCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(IncomeCategory::class, 'income_category_id');
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /**
     * Сумма доходов за период (даты включительно).
     * $unlinkedOnly — только доходы вне игр: доходы по играм уже сидят в actual_revenue игр.
     */
    public static function totalBetween(\DateTimeInterface $start, \DateTimeInterface $end, bool $unlinkedOnly = false): float
    {
        return (float) static::query()
            ->when($unlinkedOnly, fn ($q) => $q->whereNull('game_id'))
            ->whereBetween('received_on', [$start->format('Y-m-d'), $end->format('Y-m-d').' 23:59:59'])
            ->sum('amount');
    }
}
