<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class MessageScenario extends Model
{
    public const CONFIRMATION = 'confirmation';

    public const REMINDER = 'reminder';

    public const REMINDER_TODAY = 'reminder_today';

    public const AFTER_GAME = 'after_game';

    public const FEEDBACK_DEFAULT = 'game_feedback';

    public const EVENTS = [
        self::CONFIRMATION => 'Подтверждение записи',
        self::REMINDER => 'Напоминание до игры',
        self::AFTER_GAME => 'Сообщение после игры',
    ];

    public const AUDIENCES = [
        self::CONFIRMATION => 'team',
        self::REMINDER => 'team',
        self::AFTER_GAME => 'attended',
    ];

    protected $fillable = ['name', 'template', 'event', 'audience', 'timing', 'offset', 'local_time', 'enabled'];

    protected $casts = ['enabled' => 'boolean'];

    public function isStandardReminder(): bool
    {
        return in_array($this->default_key, [self::REMINDER, self::REMINDER_TODAY], true);
    }

    public function scheduledAt(Game $game, ?GameRegistration $registration = null): ?CarbonInterface
    {
        $start = $game->localStart();

        if ($this->isStandardReminder()) {
            return $this->default_key === self::REMINDER
                ? $start->subDay()->setTime(19, 0)->utc()
                : $start->setTime(12, 0)->utc();
        }

        return match ($this->timing) {
            'minutes' => $start->addMinutes($this->offset)->utc(),
            'calendar' => $start->addDays($this->offset)->setTimeFromTimeString($this->local_time)->utc(),
            default => $this->event === self::AFTER_GAME
                ? ($game->report_ready_at?->gt($start) ? $game->report_ready_at : ($game->report_ready_at ? $start->utc() : null))
                : ($registration?->registered_at ?? $registration?->created_at),
        };
    }

    public function renderMessage(Game $game, string $team, ?GameRegistration $registration = null, ?string $feedbackUrl = null): string
    {
        $start = $game->localStart();
        $values = [
            '{team}' => $team,
            '{game}' => $game->name,
            '{date}' => $start->format('d.m.Y'),
            '{time}' => $start->format('H:i'),
            '{venue}' => implode(', ', array_unique(array_filter([$game->venueName(), $game->venueRecord?->address]))) ?: 'Площадка уточняется',
        ];
        if ($registration !== null && $this->event !== self::AFTER_GAME) {
            $values += ['{players}' => $registration->players_count, '{url}' => route('games.show', $game)];
        }
        if ($this->event === self::AFTER_GAME) {
            $values['{feedback_url}'] = $feedbackUrl ?? '';
            if ($feedbackUrl !== null && ! str_contains($this->template, '{feedback_url}')) {
                return strtr($this->template, $values)."\n\nОставить отзыв\n".$feedbackUrl;
            }
        }

        return trim(strtr($this->template, $values));
    }
}
