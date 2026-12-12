<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\Team;
use App\Rules\RussianPhoneNumber;
use App\Services\ClientCommunications\ClientInbox;
use App\Services\ParticipantAuth\Provider;
use App\Services\RegistrationNotifications\DeliverRegistrations;
use App\Services\RegistrationNotifications\Messenger;
use App\Services\RegistrationNotifications\NotificationChannel;
use App\Support\RussianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GameRegistrationController
{
    public const DRAFT_SESSION = 'play.registration_draft';

    private const COMMENT_MESSAGES = [
        'comment.present' => 'Передайте текст комментария или оставьте поле пустым.',
        'comment.string' => 'Введите комментарий текстом.',
        'comment.max' => 'Комментарий должен быть не длиннее '.GameRegistration::MAX_COMMENT_LENGTH.' символов.',
    ];

    public function store(
        Request $request, Game $game, NotificationChannel $channel, DeliverRegistrations $deliveries, Messenger $messenger, ClientInbox $inbox,
    ): RedirectResponse {
        $target = redirect()->route('games.show', $game);
        $participant = $request->user('participant');

        if (! $participant instanceof Participant) {
            return $target->with('play_auth_error', 'Войдите, чтобы записать команду.');
        }

        if (! config('games.registration_enabled') || ! $game->isOpenForRegistration()
            || $participant->registrations()->whereBelongsTo($game)->whereNull('cancelled_at')->exists()) {
            return $target;
        }

        $savedPhone = RussianPhone::digits($participant->phone);
        $data = $request->validate([
            'team_id' => 'required|integer',
            'players_count' => 'required|integer|min:1|max:'.GameRegistration::MAX_PLAYERS,
            'captain_name' => 'required|string|max:255',
            'captain_phone' => $savedPhone === null
                ? ['bail', 'required', 'string', 'max:40', new RussianPhoneNumber]
                : 'exclude',
            'comment' => 'nullable|string|max:'.GameRegistration::MAX_COMMENT_LENGTH,
            'marketing' => 'sometimes|required|boolean',
        ], [
            'team_id.required' => 'Выберите свою команду.',
            'players_count.required' => 'Укажите число игроков, включая капитана.',
            'players_count.integer' => 'Число игроков должно быть целым.',
            'players_count.min' => 'Укажите хотя бы одного игрока.',
            'players_count.max' => 'Уменьшите число игроков.',
            'captain_name.required' => 'Введите имя капитана.',
            'captain_name.max' => 'Имя капитана должно быть не длиннее 255 символов.',
            'captain_phone.required' => 'Укажите телефон капитана.',
            'captain_phone.max' => 'Проверьте длину номера телефона.',
        ] + self::COMMENT_MESSAGES);

        if ($participant->provider === Provider::VK) {
            $sender = $participant->messenger_id ?? $participant->provider_subject;
            $checkedAt = now()->getTimestamp();
            $permission = $messenger->vkPermission($sender);
            if ($permission !== null) {
                $inbox->setPermission(Provider::VK, $sender, $permission, $checkedAt);
            }
        }

        $enteredPhone = RussianPhone::digits($data['captain_phone'] ?? null);
        $marketing = $data['marketing'] ?? null;
        unset($data['captain_phone'], $data['marketing']);
        $connection = DB::transaction(function () use ($game, $participant, $data, $enteredPhone, $marketing, $channel, $deliveries): ?array {
            $lockedGame = Game::query()->lockForUpdate()->find($game->id);
            if ($lockedGame === null || ! $lockedGame->isOpenForRegistration()) {
                return null;
            }

            $lockedParticipant = Participant::query()->lockForUpdate()->findOrFail($participant->id);
            $registration = $lockedGame->websiteRegistrations()->lockForUpdate()->firstOrNew(['participant_id' => $participant->id]);
            if ($registration->exists && $registration->cancelled_at === null) {
                return null;
            }

            $team = Team::query()->active()->lockForUpdate()->find($data['team_id']);
            if ($team === null || ! $team->hasParticipant($lockedParticipant, lock: true)) {
                throw ValidationException::withMessages(['team_id' => 'Выберите свою команду.']);
            }
            if ($lockedGame->activeWebsiteRegistrations()->where('team_id', $team->id)->lockForUpdate()->first() !== null) {
                throw ValidationException::withMessages(['team_id' => 'Эта команда уже записана на игру.']);
            }

            $profilePhone = RussianPhone::digits($lockedParticipant->phone);
            $phone = $profilePhone ?? $enteredPhone;
            if ($phone === null) {
                throw ValidationException::withMessages(['captain_phone' => 'Укажите телефон капитана.']);
            }

            if (! $lockedParticipant->canReceiveGameMessages()
                && ($marketing === null || ! $lockedParticipant->hasAvailableMessengerChat())) {
                return [
                    'ready' => $lockedParticipant->hasAvailableMessengerChat(),
                    'link' => $lockedParticipant->hasAvailableMessengerChat() ? null : $channel->connect($lockedParticipant, registration: true),
                    'marketing' => $marketing ?? $lockedParticipant->marketingDefault(),
                ];
            }

            if ($marketing !== null) {
                $lockedParticipant->setMarketingChoice((bool) $marketing);
                if (! $lockedParticipant->canReceiveGameMessages()) {
                    $channel->setConsent($lockedParticipant, true);
                } else {
                    $lockedParticipant->save();
                }
            }

            $registration->fill($data + ['team_name' => $team->current_name, 'captain_phone' => $phone, 'comment' => null])->forceFill([
                'cancelled_at' => null,
                'previous_team_names' => null,
                'registered_at' => now('UTC'),
                'revision' => $registration->exists ? $registration->revision + 1 : 1,
            ])->save();
            if ($lockedParticipant->phone !== $phone) {
                $lockedParticipant->update(['phone' => $phone]);
            }

            $deliveries->queueConfirmations($registration);
            $registration->setRelation('game', $lockedGame);
            $deliveries->queueReminders($registration);

            return null;
        }, attempts: 3);

        if ($connection === null) {
            $request->session()->forget(self::DRAFT_SESSION);

            return $target;
        }

        $draft = ['game' => $game->id, 'participant' => $participant->id, 'expires_at' => now()->addMinutes(15)->timestamp,
            'fields' => $data + ['captain_phone' => $enteredPhone]];
        $request->session()->put(self::DRAFT_SESSION, $draft);

        return $target->with('registration_connection', $connection + $draft);
    }

    public function connectionStatus(Request $request, Game $game): JsonResponse
    {
        $participant = $request->user('participant');
        abort_unless($participant instanceof Participant, 403);

        return response()->json(['connected' => $participant->hasAvailableMessengerChat(), 'open' => $game->isOpenForRegistration()])
            ->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, Game $game): RedirectResponse
    {
        $participant = $request->user('participant');
        abort_unless($participant instanceof Participant, 404);
        $data = $request->validate([
            'registration_id' => 'sometimes|required|integer',
            'action' => 'required|in:players,comment,cancel',
            'players_count' => 'exclude_unless:action,players|required|integer|min:1|max:'.GameRegistration::MAX_PLAYERS,
            'comment' => 'exclude_unless:action,comment|present|nullable|string|max:'.GameRegistration::MAX_COMMENT_LENGTH,
        ], self::COMMENT_MESSAGES);

        $updated = DB::transaction(function () use ($participant, $game, $data): bool {
            $lockedGame = Game::query()->lockForUpdate()->findOrFail($game->id);
            $registration = $lockedGame->websiteRegistrations()
                ->when(isset($data['registration_id']), fn ($row) => $row->whereKey($data['registration_id']),
                    fn ($row) => $row->where('participant_id', $participant->id))
                ->lockForUpdate()->firstOrFail();
            if ($registration->team_id !== null) {
                $team = Team::query()->lockForUpdate()->findOrFail($registration->team_id);
                abort_unless($team->hasParticipant($participant, lock: true), 404);
                $registration->setRelation('team', $team);
            }
            abort_unless($registration->canManage($participant), 404);
            if ($registration->cancelled_at !== null || ! $lockedGame->isOpenForRegistration()) {
                return false;
            }

            return match ($data['action']) {
                'cancel' => $registration->forceFill(['cancelled_at' => now('UTC')])->save(),
                'comment' => $registration->update(['comment' => $data['comment']]),
                'players' => $registration->update(['players_count' => $data['players_count']]),
            };
        }, attempts: 3);

        $target = redirect()->route('games.show', $game);
        if ($updated && $data['action'] === 'comment') {
            $target->with('play_status', $data['comment'] === null ? 'Комментарий удалён.' : 'Комментарий сохранён.');
        }

        return $target;
    }
}
