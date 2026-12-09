<?php

namespace App\Http\Controllers;

use App\Models\Participant;
use App\Models\Team;
use App\Models\TeamAccessRequest;
use App\Services\TeamAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TeamAccessController
{
    public function store(Request $request, TeamAccess $teams): RedirectResponse
    {
        $participant = $request->user('participant');
        abort_unless($participant instanceof Participant, 404);
        $name = $request->input('name');
        $search = is_string($name) ? mb_substr($name, 0, 255) : null;
        $target = route('play.account', [
            'section' => 'teams', 'game' => $request->integer('game_id') ?: null,
            'team_name' => $request->boolean('from_search') ? $search : null,
        ]);
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'kind' => 'required|in:claim,join',
            'explanation' => 'required_if:kind,claim|nullable|string|max:500',
            'team_id' => 'required_if:kind,join|nullable|integer',
            'game_id' => 'nullable|integer|exists:games,id',
        ], [
            'explanation.required_if' => 'Расскажите, как мы можем узнать вашу команду.',
            'explanation.max' => 'Пояснение должно быть не длиннее 500 символов.',
            'team_id.required_if' => 'Выберите команду.',
        ]);
        if ($validator->fails()) {
            return redirect($target)->withInput()->withErrors($validator, 'teamAccess')
                ->with('team_access_name', $search);
        }

        try {
            $teams->request($participant, $validator->validated());
        } catch (ValidationException $error) {
            return redirect($target)->withInput()->withErrors($error->errors(), 'teamAccess')->with('team_access_name', $name);
        }

        return redirect($target)->with('play_status', 'Запрос на рассмотрении.');
    }

    public function review(Request $request, TeamAccessRequest $access, TeamAccess $teams): RedirectResponse
    {
        $participant = $request->user('participant');
        abort_unless($participant instanceof Participant, 404);
        $decision = $request->validate(['approve' => 'required|boolean']);
        $reviewed = $teams->reviewJoin($access, $participant, (bool) $decision['approve']);

        return redirect()->route('play.account', ['section' => 'teams'])
            ->with('play_status', $reviewed ? 'Решение сохранено.' : 'Запрос уже рассмотрен.');
    }

    public function remove(Request $request, Team $team, TeamAccess $teams): RedirectResponse
    {
        $participant = $request->user('participant');
        abort_unless($participant instanceof Participant, 404);
        $data = $request->validate(['member_id' => 'required|integer']);
        $teams->removeMember($team, $participant, $data['member_id']);

        return redirect()->route('play.account', ['section' => 'teams'])
            ->with('play_status', $participant->id === (int) $data['member_id'] ? 'Вы вышли из команды.' : 'Участник удалён из команды.');
    }
}
