<?php

namespace App\Http\Controllers;

use App\Exceptions\TeamNameTaken;
use App\Models\Game;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\Team;
use App\Models\TeamMembershipPeriod;
use App\Rules\RussianPhoneNumber;
use App\Services\CaptainTeams;
use App\Services\ClientCommunications\ClientInbox;
use App\Support\RussianPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PlayerAccountController
{
    public function profile(Request $request): RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            return redirect()->route('play.login');
        }

        $data = $request->validate([
            'phone' => ['sometimes', 'bail', 'required', 'string', 'max:40', new RussianPhoneNumber],
            'marketing' => 'sometimes|required|boolean',
            'game_id' => 'nullable|integer',
        ], [
            'phone.required' => 'Введите номер телефона.',
            'phone.max' => 'Проверьте длину номера телефона.',
        ]);
        DB::transaction(function () use ($participant, $data): void {
            $locked = Participant::query()->lockForUpdate()->findOrFail($participant->id);
            if (isset($data['phone'])) {
                $locked->phone = RussianPhone::digits($data['phone']);
            }
            if (array_key_exists('marketing', $data)) {
                $locked->setMarketingChoice((bool) $data['marketing']);
            }
            $locked->save();
        }, attempts: 3);

        $game = isset($data['phone'], $data['game_id']) ? Game::find($data['game_id']) : null;
        $target = $game?->isOpenForRegistration()
            ? redirect()->route('games.show', $game)
            : redirect()->route('play.account', ['section' => 'profile']);

        return $target->with('play_status', isset($data['phone']) ? 'Телефон сохранён.' : 'Настройки сохранены.');
    }

    public function createTeam(Request $request): RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            return redirect()->route('play.login');
        }

        $name = $request->input('name');
        if (is_string($name)) {
            $request->merge(['name' => Team::cleanName($name)]);
        }
        $data = $request->validate(['name' => 'required|string|max:255', 'game_id' => 'nullable|integer'], [
            'name.required' => 'Введите название команды.',
            'name.max' => 'Название команды должно быть не длиннее 255 символов.',
        ]);
        try {
            $team = DB::transaction(function () use ($participant, $data): Team {
                $team = $participant->teams()->create([
                    'current_name' => $data['name'], 'captain_name' => $participant->name, 'lifecycle_stage' => 'новая',
                ]);
                TeamMembershipPeriod::begin($team, $participant->id);

                return $team;
            }, attempts: 3);
        } catch (TeamNameTaken) {
            return redirect()->route('play.account', ['section' => 'teams', 'game' => $data['game_id'] ?? null])
                ->withErrors(['name' => 'Это название команды уже занято.'])->withInput()->with('team_access_name', $data['name']);
        }
        $game = isset($data['game_id']) ? Game::find($data['game_id']) : null;

        return $game?->isOpenForRegistration()
            ? redirect()->route('games.show', ['game' => $game, 'team' => $team->id])
            : redirect()->route('play.account', ['section' => 'teams'])->with('play_status', 'Команда создана.');
    }

    public function renameTeam(Request $request, int $team, CaptainTeams $teams): RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            return redirect()->route('play.login');
        }

        $rawName = $request->input('rename_name');
        $validator = Validator::make(
            ['rename_name' => is_string($rawName) ? Team::cleanName($rawName) : $rawName],
            ['rename_name' => 'required|string|max:255'],
            [
                'rename_name.required' => 'Введите название команды.',
                'rename_name.string' => 'Введите название команды текстом.',
                'rename_name.max' => 'Название команды должно быть не длиннее 255 символов.',
            ],
        );
        $target = redirect()->route('play.account', ['section' => 'teams', 'game' => $request->integer('game_id') ?: null])
            ->withFragment('my-team-'.$team);

        if ($validator->fails()) {
            return $target->withInput()->with('team_rename_error', ['team' => $team, 'message' => $validator->errors()->first('rename_name')]);
        }

        try {
            $teams->rename($participant, $team, $validator->validated()['rename_name']);
        } catch (TeamNameTaken $error) {
            return $target->withInput()->with('team_rename_error', ['team' => $team, 'message' => $error->getMessage()]);
        }

        return $target->with('play_status', 'Название команды сохранено.');
    }

    public function requestTeamDeletion(Request $request, int $team, CaptainTeams $teams): RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            return redirect()->route('play.login');
        }

        $pending = $teams->requestDeletion($participant, $team);

        return redirect()->route('play.account', ['section' => 'teams', 'game' => $request->integer('game_id') ?: null])
            ->with('play_status', $pending
                ? 'Запрос отправлен. Команда будет удалена после подтверждения администратором.'
                : 'Команда уже удалена.');
    }

    public function contact(Request $request, Game $game, ClientInbox $inbox): RedirectResponse
    {
        $participant = $request->user('participant');
        abort_unless($participant instanceof Participant
            && GameRegistration::query()->whereBelongsTo($game)
                ->when($game->isOpenForRegistration(), fn ($entry) => $entry->visibleTo($participant),
                    fn ($entry) => $entry->where('participant_id', $participant->id))->exists(), 404);

        $url = $inbox->organizerUrl($participant, $game);
        if ($url === null) {
            return redirect()->route('games.show', $game)->with('play_status', 'Откройте настройки мессенджера в личном кабинете. Канал организатора пока недоступен.');
        }

        return redirect()->away($url);
    }
}
