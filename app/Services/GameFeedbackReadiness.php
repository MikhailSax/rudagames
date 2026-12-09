<?php

namespace App\Services;

use App\Models\ClientMessage;
use App\Models\Game;
use App\Models\GameParticipation;
use App\Models\MessageScenario;
use App\Models\Participant;
use App\Models\TeamMembershipPeriod;
use App\Services\ClientCommunications\AfterGameMessages;
use App\Services\ClientCommunications\ClientOutbox;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class GameFeedbackReadiness
{
    public function __construct(
        private PlayedGames $history,
        private AfterGameMessages $afterGame,
        private ClientOutbox $outbox,
    ) {}

    /**
     * @param  Collection<int, GameParticipation>  $rows
     * @return array{history_problem: ?string, queue_problem: ?string, due: ?CarbonInterface, teams: Collection<int, covariant array<string, mixed>>}
     */
    public function forGame(Game $game, Collection $rows, ?MessageScenario $scenario, ?int $detailsRow): array
    {
        $historyProblem = $this->history->historyProblem($game);
        $due = $scenario?->scheduledAt($game);
        $queueProblem = $scenario === null ? 'Послеигровых сценариев нет.'
            : $this->afterGame->queueProblem($game, $scenario, $due, manual: true);
        $automaticProblem = $scenario === null ? $queueProblem : $this->afterGame->queueProblem($game, $scenario, $due);

        $membership = $this->history->membershipAtGame($game)->whereIn('team_id', $rows->pluck('team_id'))
            ->distinct()->get(['team_id', 'participant_id'])->groupBy('team_id');
        $members = Participant::query()->whereKey($membership->flatten(1)->pluck('participant_id')->unique()->values()->all())
            ->get()->keyBy('id');
        $messages = $scenario === null ? collect() : ClientMessage::query()->whereBelongsTo($game)
            ->whereBelongsTo($scenario, 'scenario')->where('kind', 'after_game')->with('participant')
            ->get()->groupBy('participation_id');

        $teams = $rows->map(function (GameParticipation $row) use ($game, $scenario, $historyProblem, $queueProblem, $automaticProblem, $due, $membership, $members, $messages, $detailsRow): array {
            $atGame = $membership->get($row->team_id, collect())->map(fn ($period) => $members->get($period->participant_id))->filter()->keyBy('id');
            $rowMessages = $messages->get($row->id, collect());
            $rowHistoryProblem = $row->players_count <= 0 ? 'Неявка команды.' : $historyProblem;
            $recipients = ($this->history->covers($game) && $row->players_count > 0
                ? $atGame : $this->afterGame->recipients($game, $row)->keyBy('id'));
            $reason = $queueProblem ?? match (true) {
                $row->players_count <= 0 => 'Неявка команды.',
                $recipients->isNotEmpty() => null,
                $this->history->covers($game) => 'На момент игры у команды не было участников с аккаунтом.',
                $row->websiteRegistration?->cancelled_at !== null => 'Сопоставленная заявка отменена.',
                $row->websiteRegistration !== null => 'У сопоставленной заявки нет аккаунта.',
                default => 'Нужно сопоставить с заявкой или привязать капитана.',
            };
            $delivery = $rowMessages->keyBy('participant_id');
            $messagesByKey = $rowMessages->keyBy('event_key');
            $problems = $recipients->map(fn (Participant $participant) => $reason
                ?? $this->outbox->problem($participant, 'after_game')
                ?? ($scenario === null ? null : $this->existingMessageProblem(
                    $messagesByKey->get($this->afterGame->eventKey($scenario, $game, $row, $participant)),
                )));
            $canQueue = $problems->filter(fn (?string $problem) => $problem === null)->count();
            if ($canQueue === 0 && $reason === null) {
                $reason = $problems->filter()->unique()->implode(' · ');
            }

            $details = collect();
            if ($row->id === $detailsRow) {
                $people = Participant::query()->whereIn('id', TeamMembershipPeriod::query()
                    ->where('team_id', $row->team_id)->select('participant_id'))->orderBy('name')->orderBy('id')->get()->keyBy('id')
                    ->union($recipients)->union($rowMessages->pluck('participant')->filter()->keyBy('id'));
                $details = $people->map(fn (Participant $participant) => [
                    'participant' => $participant,
                    'history' => $rowHistoryProblem ?? ($atGame->has($participant->id)
                        ? 'Видит игру в кабинете.' : 'Вступил после игры или вышел до её начала.'),
                    'readiness' => $recipients->has($participant->id)
                        ? ($problems->get($participant->id) ?? 'Можно поставить в очередь.')
                        : ($queueProblem ?? ($row->players_count <= 0 ? 'Неявка команды.' : 'Аккаунт вне аудитории сценария.')),
                    'message' => $delivery->get($participant->id),
                ]);
            }

            return [
                'row' => $row,
                'history_count' => $rowHistoryProblem === null ? $atGame->count() : 0,
                'history_problem' => $rowHistoryProblem,
                'queue_count' => $canQueue,
                'queue_reason' => $reason,
                'automatic_problem' => $canQueue > 0 ? ($automaticProblem
                    ?? ($due === null ? null : $this->afterGame->automaticAudienceProblem($game, $row, $due))) : null,
                'delivery' => $rowMessages->countBy(fn (ClientMessage $message) => $message->statusLabel()),
                'details' => $details,
            ];
        });

        return ['history_problem' => $historyProblem, 'queue_problem' => $queueProblem, 'due' => $due, 'teams' => $teams];
    }

    private function existingMessageProblem(?ClientMessage $message): ?string
    {
        return $message === null || in_array($message->status, ['blocked', 'failed', 'skipped'], true)
            ? null : 'Сообщение уже создано: '.$message->statusLabel().'.';
    }
}
