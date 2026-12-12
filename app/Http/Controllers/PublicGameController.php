<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\Team;
use App\Models\TeamAccessRequest;
use App\Services\PlayedGames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class PublicGameController
{
    public const ACCOUNT_SECTIONS = [
        'games' => 'Игры',
        'played' => 'Сыгранные игры',
        'teams' => 'Мои команды',
        'profile' => 'Персональные данные',
    ];

    public function index(): View|RedirectResponse
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('admin.analytics');
        }

        return view('public-games.index', ['games' => $this->upcomingGames()]);
    }

    public function show(Request $request, string $game): Response
    {
        $game = $this->publicGames()->findOrFail($game);
        $participant = $request->user('participant');
        $registrations = collect();
        $teams = collect();
        $canRegister = false;
        $draft = [];
        if ($participant instanceof Participant) {
            $registrations = $game->websiteRegistrations()
                ->when($game->isOpenForRegistration(), fn ($entry) => $entry->visibleTo($participant),
                    fn ($entry) => $entry->where('participant_id', $participant->id))
                ->with(['team', 'deliveries.scenario'])->orderBy('id')->get();
            $active = $registrations->whereNull('cancelled_at');
            $teams = Team::query()->availableTo($participant)->orderBy('current_name')->get()
                ->whereNotIn('id', $active->pluck('team_id')->filter());
            $canRegister = ! $game->activeWebsiteRegistrations()->where('participant_id', $participant->id)->exists();
            $saved = $request->session()->get(GameRegistrationController::DRAFT_SESSION);
            if (($saved['game'] ?? null) === $game->id && ($saved['participant'] ?? null) === $participant->id
                && ($saved['expires_at'] ?? 0) > now()->timestamp) {
                $draft = $saved['fields'];
            }
        }

        return response()->view('public-games.show', compact('game', 'participant', 'registrations', 'teams', 'canRegister', 'draft'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function account(Request $request, PlayedGames $playedGames): Response|RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            return redirect()->route('play.login');
        }

        $section = $request->query('section', 'games');
        $sections = self::ACCOUNT_SECTIONS;
        abort_unless(is_string($section) && isset($sections[$section]), 404);
        $played = $section === 'played' ? $playedGames->forPlayer($participant)->with('game.venueRecord')
            ->orderByDesc('games.played_at')->orderByDesc('game_participations.id')->simplePaginate(15)->withQueryString() : null;
        $games = $section === 'games' ? $this->upcomingGames() : collect();
        $activeRegistrations = GameRegistration::query()->visibleTo($participant)
            ->whereIn('game_id', $games->pluck('id'))->whereNull('cancelled_at')->orderBy('id')->get()->groupBy('game_id');
        $history = $section === 'games' ? $participant->registrations()
            ->where(fn (Builder $query) => $query->whereNotIn('game_id', $games->pluck('id'))->orWhereNotNull('cancelled_at'))
            ->with('game')->latest('id')->simplePaginate(10)->withQueryString() : null;
        $teams = collect();
        $accessRequests = collect();
        $joinRequests = collect();
        $matchingTeams = collect();
        $pendingSearchRequests = collect();
        $teamSearch = '';
        $pendingJoins = TeamAccessRequest::query()->pending()->where('kind', TeamAccessRequest::JOIN)
            ->whereHas('team', fn (Builder $team) => $team->active()->where('captain_participant_id', $participant->id));
        $pendingJoinCount = $pendingJoins->count();
        if ($section === 'teams') {
            $teams = Team::query()->availableTo($participant)->with('latestDeletionRequest')
                ->orderBy('current_name')->orderBy('id')->get();
            $captainedTeams = $teams->where('captain_participant_id', $participant->id);
            $captainedTeams->load('members:id,name');
            $accessRequests = TeamAccessRequest::query()->where('participant_id', $participant->id)
                ->with(['team:id,archived_at', 'game:id,name,played_at,cancelled_at'])->latest('id')
                ->simplePaginate(10, pageName: 'accessPage')->withQueryString();
            $joinRequests = $pendingJoins
                ->with('participant:id,name')->oldest('id')->get()->groupBy('team_id');
            $search = $request->query('team_name', session('team_access_name', ''));
            if (is_string($search)) {
                $teamSearch = Team::cleanName(mb_substr($search, 0, 255));
            }
            if ($teamSearch !== '') {
                $matchingTeams = Team::query()->active()->matchingName($teamSearch)
                    ->orderBy('id')->get(['id', 'current_name', 'captain_participant_id', 'last_game_at']);
                $pendingSearchRequests = TeamAccessRequest::query()->pending()->where('participant_id', $participant->id)
                    ->where(fn (Builder $query) => $query->whereIn('team_id', $matchingTeams->modelKeys())
                        ->orWhere(fn (Builder $claim) => $claim->where('kind', TeamAccessRequest::CLAIM)
                            ->where('name_key', Team::nameFingerprint($teamSearch))))
                    ->oldest('id')->get();
            }
        }
        $teamNameCounts = $teams->countBy(fn (Team $team): string => Team::nameKey($team->current_name));
        $returnGame = in_array($section, ['teams', 'profile'], true) && $request->integer('game') > 0
            ? $this->publicGames()->upcoming()->whereNull('cancelled_at')->find($request->integer('game')) : null;

        return response()->view('public-games.account', compact('participant', 'section', 'games', 'activeRegistrations', 'history', 'teams',
            'teamNameCounts', 'returnGame', 'accessRequests', 'joinRequests', 'matchingTeams', 'teamSearch',
            'pendingSearchRequests', 'pendingJoinCount', 'played', 'sections'))
            ->header('Cache-Control', 'private, no-store');
    }

    /** @return Collection<int, Game> */
    private function upcomingGames(): Collection
    {
        return $this->publicGames()->upcoming()->whereNull('cancelled_at')
            ->orderBy('played_at')->orderBy('id')->get();
    }

    /** @return Builder<Game> */
    private function publicGames(): Builder
    {
        return Game::query()
            ->select(['id', 'name', 'played_at', 'venue', 'venue_id', 'cost', 'cancelled_at'])
            ->with('venueRecord:id,name,address');
    }
}
