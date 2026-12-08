<?php

namespace App\Services\ClientCommunications;

use App\Models\ClientMessage;
use App\Models\Game;
use App\Models\GameParticipation;
use App\Models\MessageScenario;
use App\Models\Participant;
use App\Services\PlayedGames;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class AfterGameMessages
{
    public function __construct(private PlayedGames $playedGames) {}

    public function queueDue(): void
    {
        $scenarios = MessageScenario::query()->where('event', MessageScenario::AFTER_GAME)->where('enabled', true)->get();
        foreach ($scenarios as $scenario) {
            Game::query()->past()->whereNotNull('report_ready_at')->whereNull('cancelled_at')
                ->where('played_at', '>=', $scenario->created_at->copy()->setTimezone(config('games.timezone'))->subDays(31)->format('Y-m-d H:i:s'))
                ->with('venueRecord')->chunkById(100, function ($games) use ($scenario): void {
                    foreach ($games as $game) {
                        $this->queue($game, $scenario);
                    }
                });
        }
    }

    public function queue(Game $game, MessageScenario $scenario, bool $manual = false): int
    {
        $due = $scenario->scheduledAt($game);
        $withFeedback = $this->playedGames->covers($game);
        if (! $scenario->enabled || $scenario->event !== MessageScenario::AFTER_GAME
            || ($scenario->default_key === MessageScenario::FEEDBACK_DEFAULT && ! $withFeedback)
            || $game->cancelled_at !== null || $game->isUpcoming() || $game->report_ready_at === null
            || $due === null || $due->isFuture() || (! $manual && ($due->lt($scenario->created_at) || $game->report_ready_at->gt($due)))) {
            return 0;
        }

        $queued = 0;
        $rows = $game->participations()->whereNotNull('report_confirmed_at')->where('players_count', '>', 0)
            ->with(['team.captainParticipant', 'websiteRegistration.participant'])->get();
        foreach ($rows as $row) {
            $url = $withFeedback ? route('play.feedback.show', $row) : null;
            $body = $scenario->renderMessage($game, $row->websiteRegistration?->team_name ?? $row->team_name_at_time, feedbackUrl: $url);
            foreach ($this->recipients($game, $row, $manual ? null : $due) as $recipient) {
                if (($withFeedback || $manual) && app(ClientOutbox::class)->problem($recipient, 'after_game') !== null) {
                    continue;
                }

                $key = "after:{$scenario->id}:{$game->id}:{$row->id}";
                if ($withFeedback) {
                    $key .= ":participant:{$recipient->id}";
                }
                $queued += $this->enqueue($key, $recipient, $game, $row, $scenario, $due, $body, $manual);
            }
        }

        return $queued;
    }

    private function enqueue(string $key, Participant $recipient, Game $game, GameParticipation $row, MessageScenario $scenario, CarbonInterface $due, string $body, bool $manual): int
    {
        $values = [
            'participant_id' => $recipient->id, 'game_id' => $game->id, 'team_id' => $row->team_id,
            'participation_id' => $row->id, 'scenario_id' => $scenario->id, 'kind' => 'after_game',
            'body' => $body, 'occurred_at' => now('UTC'), 'scheduled_for' => $due,
            'next_attempt_at' => now('UTC'), 'manual' => $manual,
        ];
        $message = ClientMessage::firstOrCreate(['event_key' => $key], $values);
        if ($message->wasRecentlyCreated) {
            return 1;
        }

        return $manual ? ClientMessage::query()->whereKey($message->id)->whereIn('status', ['blocked', 'failed', 'skipped'])
            ->update($values + ['status' => 'pending', 'attempts' => 0, 'last_error' => null]) : 0;
    }

    /** @return Collection<int, Participant> */
    public function recipients(Game $game, GameParticipation $row, ?CarbonInterface $cutoff = null): Collection
    {
        if ($row->report_confirmed_at === null || $row->players_count <= 0
            || ($cutoff !== null && $row->report_confirmed_at->gt($cutoff))) {
            return collect();
        }
        if ($this->playedGames->covers($game)) {
            return $this->playedGames->participants($game, $row)->orderBy('id')->get();
        }

        return collect([$this->recipient($row, $cutoff)])->filter();
    }

    private function recipient(GameParticipation $row, ?CarbonInterface $cutoff = null): ?Participant
    {
        $registration = $row->websiteRegistration;
        if ($registration !== null) {
            if ($registration->cancelled_at !== null || ($cutoff !== null && $row->registration_matched_at?->gt($cutoff))) {
                return null;
            }

            return $registration->participant;
        }

        return $row->team?->captainParticipant;
    }

    public function stillEligible(ClientMessage $message): bool
    {
        $row = $message->participation;
        $game = $message->game;
        $scenario = $message->scenario;
        if ($row === null || $game === null || $scenario === null || ! $scenario->enabled
            || $game->report_ready_at === null || $game->cancelled_at !== null || $game->isUpcoming()
            || ($scenario->default_key === MessageScenario::FEEDBACK_DEFAULT && ! $this->playedGames->covers($game))) {
            return false;
        }

        $due = $scenario->scheduledAt($game);
        if ($due === null || $due->isFuture() || (! $message->manual && (! $due->equalTo($message->scheduled_for) || $game->report_ready_at->gt($due)))) {
            return false;
        }

        return $this->recipients($game, $row, $message->manual ? null : $due)->contains('id', $message->participant_id);
    }
}
