<?php

namespace App\Http\Controllers;

use App\Models\GameFeedback;
use App\Models\GameParticipation;
use App\Models\Participant;
use App\Services\ClientCommunications\ClientOutbox;
use App\Services\PlayedGames;
use App\Services\RegistrationNotifications\NotificationChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PlayedGameController
{
    public function show(Request $request, int $participation, PlayedGames $games, ClientOutbox $outbox): Response|RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            $request->session()->put('play.feedback_return', $participation);

            return redirect()->route('play.login');
        }

        $row = $games->forPlayer($participant)->with(['game.venueRecord', 'team'])->findOrFail($participation);
        $feedback = $this->feedback($row)->where('participant_id', $participant->id)->first();
        $reviews = $row->team->hasParticipant($participant)
            ? $this->feedback($row)->with('participant:id,name')->latest('id')->simplePaginate(15) : null;
        $draft = $request->session()->get('play.feedback_draft');
        if (($draft['row'] ?? null) !== $row->id || ($draft['author'] ?? null) !== $participant->id) {
            $draft = [];
        }
        $problem = $outbox->problem($participant, 'feedback');

        return response()->view('public-games.played-game', compact('row', 'feedback', 'reviews', 'draft', 'problem'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $participation, PlayedGames $games, ClientOutbox $outbox, NotificationChannel $channel): RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            return redirect()->route('play.feedback.show', $participation);
        }
        $row = $games->forPlayer($participant)->findOrFail($participation);
        $target = redirect()->route('play.feedback.show', $row);

        return DB::transaction(function () use ($request, $row, $participant, $outbox, $channel, $target): RedirectResponse {
            $author = Participant::query()->lockForUpdate()->findOrFail($participant->id);
            $problem = $outbox->problem($author, 'feedback');
            $data = $request->validate([
                'rating' => [$problem === null ? 'required' : 'nullable', 'integer', 'between:1,5'],
                'comment' => ['nullable', 'string', 'max:2000'],
            ], [
                'rating.required' => 'Выберите оценку от 1 до 5.',
                'rating.between' => 'Выберите оценку от 1 до 5.',
                'comment.max' => 'Комментарий должен быть не длиннее 2000 символов.',
            ]);

            if ($problem !== null) {
                $request->session()->put('play.feedback_draft', $data + ['row' => $row->id, 'author' => $author->id]);
                return $this->connect($author, $channel, $target);
            }

            $feedback = $this->feedback($row)->where('participant_id', $author->id)->lockForUpdate()->first()
                ?? new GameFeedback(['game_id' => $row->game_id, 'team_id' => $row->team_id, 'participant_id' => $author->id]);
            $feedback->fill(['rating' => $data['rating'], 'comment' => $data['comment'] ?? null]);
            if ($feedback->exists && $feedback->isDirty(['rating', 'comment'])) {
                $feedback->fill(['processed_at' => null, 'edited' => true]);
            }
            $feedback->save();
            $request->session()->forget('play.feedback_draft');

            return $target->with('play_status', 'Отзыв сохранён.');
        }, attempts: 3);
    }

    private function connect(Participant $author, NotificationChannel $channel, RedirectResponse $target): RedirectResponse
    {
        if ($author->hasAvailableMessengerChat() && $author->notification_status !== Participant::ENABLED) {
            $channel->setConsent($author, true);

            return $target->with('play_notification_status', 'Личные сообщения включены. Теперь можно отправить отзыв.');
        }

        $link = $channel->connect($author);
        if ($link === null) {
            return $target->with('play_notification_status', 'Подключение в мессенджере пока недоступно.');
        }

        return $author->provider->value === 'vk'
            ? $target->with('play_vk_link', $link)
            : $target->with('play_telegram_feedback_link', $link['url']);
    }

    private function feedback(GameParticipation $row): Builder
    {
        return GameFeedback::query()->where('game_id', $row->game_id)->where('team_id', $row->team_id);
    }
}
