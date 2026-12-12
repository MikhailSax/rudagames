<?php

namespace App\Services\ClientCommunications;

use App\Models\ClientMessage;
use App\Models\Game;
use App\Models\Participant;
use Illuminate\Support\Facades\DB;

class GameNotices
{
    public function __construct(private ClientOutbox $outbox) {}

    /** @return array{recipients: list<int>, unavailable: list<string>, unsubscribed: int} */
    public function preview(Game $game, bool $includeUnsubscribed): array
    {
        $recipients = [];
        $unavailable = [];
        $unsubscribed = 0;
        $seen = [];
        foreach ($game->activeWebsiteRegistrations()->with(['participant', 'team.captainParticipant'])->get() as $registration) {
            if ($registration->team?->captainParticipant === null) {
                $unavailable[] = $registration->team_name.' · у команды не подключён аккаунт капитана';
            }
            foreach ($registration->messageRecipients() as $participant) {
                if (isset($seen[$participant->id])) {
                    continue;
                }
                $seen[$participant->id] = true;
                $subscribed = $participant->marketing_consent_at !== null;
                $problem = $this->outbox->problem($participant, $this->kind($includeUnsubscribed));
                if ($problem !== null) {
                    $name = $participant->name ?: 'Игрок №'.$participant->id;
                    $unavailable[] = $name.' · '.$registration->team_name.' · '.$problem;

                    continue;
                }

                $recipients[] = $participant->id;
                $unsubscribed += (int) ! $subscribed;
            }
        }

        return compact('recipients', 'unavailable', 'unsubscribed');
    }

    /** @param list<int> $approved */
    public function queue(
        Game $game, string $key, ?string $revision, string $body, bool $includeUnsubscribed, array $approved, int $staffId,
    ): ?int {
        return DB::transaction(function () use ($game, $key, $revision, $body, $includeUnsubscribed, $approved, $staffId): ?int {
            $locked = Game::query()->lockForUpdate()->findOrFail($game->id);
            if ($revision !== null && ($locked->notice_draft['id'] ?? null) !== $revision) {
                return null;
            }
            $prefix = 'game-notice:'.$key.':';
            $existing = ClientMessage::where('game_id', $locked->id)->where('event_key', 'like', $prefix.'%')->count();
            if ($existing > 0) {
                return $existing;
            }

            $eligible = array_intersect($approved, $this->preview($locked, $includeUnsubscribed)['recipients']);
            foreach ($eligible as $participantId) {
                ClientMessage::create([
                    'event_key' => $prefix.$participantId,
                    'participant_id' => $participantId,
                    'game_id' => $locked->id,
                    'game_notice_revision' => $revision,
                    'staff_id' => $staffId,
                    'kind' => $this->kind($includeUnsubscribed),
                    'body' => $body,
                    'status' => 'pending',
                    'manual' => true,
                    'occurred_at' => now('UTC'),
                    'next_attempt_at' => now('UTC'),
                ]);
            }

            return count($eligible);
        }, attempts: 3);
    }

    public static function stillEligible(ClientMessage $message, Participant $participant): bool
    {
        $game = $message->game;
        if ($game === null || ($message->game_notice_revision !== null
            && ($game->notice_draft['id'] ?? null) !== $message->game_notice_revision)) {
            return false;
        }

        return $game->activeWebsiteRegistrations()->where(fn ($query) => $query
            ->where('participant_id', $participant->id)
            ->orWhereHas('team', fn ($team) => $team->where('captain_participant_id', $participant->id)))->exists();
    }

    private function kind(bool $includeUnsubscribed): string
    {
        return $includeUnsubscribed ? ClientMessage::GAME_NOTICE : ClientMessage::SUBSCRIBER_GAME_NOTICE;
    }
}
