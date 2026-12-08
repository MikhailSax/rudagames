<?php

namespace App\Livewire\Admin;

use App\Models\Game;
use App\Models\GameRegistration;
use App\Models\RudaRegistration;
use App\Support\RussianPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;
use PDOException;

class CurrentRegistration extends Component
{
    use WithoutUrlPagination, WithPagination;

    public string $search = '';

    #[Locked]
    public array $expandedGameIds = [];

    public function updatedSearch(): void
    {
        $this->resetPage('registrationPage');
    }

    public function clearSearch(): void
    {
        $this->reset('search');
        $this->updatedSearch();
    }

    public function toggleGame(int $gameId): void
    {
        if (in_array($gameId, $this->expandedGameIds, true)) {
            $this->expandedGameIds = array_values(array_diff($this->expandedGameIds, [$gameId]));

            return;
        }

        $this->expandedGameIds[] = $gameId;
    }

    /** @return Builder<Game> */
    private function openGames(): Builder
    {
        return Game::query()->upcoming()->whereNull('cancelled_at');
    }

    /** @return Builder<Game> */
    private function searchGames(string $search): Builder
    {
        $query = $this->openGames();
        if ($search === '') {
            return $query;
        }

        $connection = $query->getConnection();
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') {
            // SQLite's built-in LOWER only handles ASCII.
            $connection->getReadPdo()->sqliteCreateFunction(
                'mb_lower',
                static fn (?string $value): ?string => $value === null ? null : mb_strtolower($value),
                1,
            );
        }

        $pattern = '%'.strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $matches = fn (Builder $builder, string $column) => $builder->whereRaw(
            match ($driver) {
                'sqlite' => "mb_lower($column) LIKE ? ESCAPE '!'",
                // Compare exact characters after lowercasing, even with an accent-insensitive collation.
                'mysql', 'mariadb' => "CAST(LOWER($column) AS BINARY) LIKE ? ESCAPE '!'",
                default => "LOWER($column) LIKE ? ESCAPE '!'",
            },
            [$pattern],
        );
        $teamNameMatches = fn (Builder $registrations) => $matches($registrations, 'team_name');

        return $query->where(fn (Builder $games) => $matches($games, 'name')
            ->orWhereHas('activeWebsiteRegistrations', $teamNameMatches)
            ->orWhereHas('rudaRegistrations', $teamNameMatches));
    }

    private function registrationRows(Game $game): Collection
    {
        $website = $game->activeWebsiteRegistrations->map(fn (GameRegistration $registration) => [
            'id' => $registration->id,
            'source' => 'Сайт',
            'team' => trim((string) $registration->team_name),
            'players' => $registration->players_count,
            'contact' => trim((string) $registration->captain_name),
            'captain' => $registration->team?->captainParticipant?->name,
            'phone' => RussianPhone::international($registration->captain_phone),
            'time' => $registration->registered_at ?? $registration->created_at,
            'comment' => $registration->comment,
        ]);
        $ruda = $game->rudaRegistrations->map(fn (RudaRegistration $registration) => [
            'id' => $registration->id,
            'source' => 'Руда',
            'team' => trim((string) $registration->team_name),
            'players' => null,
            'contact' => trim((string) $registration->captain_name) ?: trim((string) $registration->registrant_name),
            'captain' => null,
            'phone' => $registration->smsPhone(),
            'time' => $registration->created_at,
            'comment' => null,
        ]);

        return $website->concat($ruda)
            ->sortBy([['time', 'asc'], ['source', 'asc'], ['id', 'asc']])->values();
    }

    public function render()
    {
        $enabled = config('games.registration_enabled');
        $term = Str::trim($this->search);
        $games = null;
        $rows = collect();
        $loadFailed = false;

        if ($enabled) {
            try {
                $query = $this->searchGames($term)
                    ->with(['product', 'category', 'venueRecord'])
                    ->withCount(['activeWebsiteRegistrations as website_count', 'rudaRegistrations as ruda_count'])
                    ->withSum('activeWebsiteRegistrations as website_players', 'players_count')
                    ->orderBy('played_at')->orderBy('id');
                $games = $query->paginate(20, pageName: 'registrationPage');

                if ($games->currentPage() > $games->lastPage()) {
                    $this->setPage($games->lastPage(), 'registrationPage');
                    $games = $query->paginate(20, pageName: 'registrationPage');
                }

                // Recheck availability on every request before reading the expanded rosters.
                $expanded = $games->getCollection()->whereIn('id', $this->expandedGameIds);
                $hidden = array_diff($this->expandedGameIds, $expanded->modelKeys());
                if ($hidden !== []) {
                    $stillOpen = $this->openGames()->whereKey($hidden)->pluck('id')->all();
                    $this->expandedGameIds = array_merge($expanded->modelKeys(), $stillOpen);
                }

                $expanded->load(['activeWebsiteRegistrations.team.captainParticipant', 'rudaRegistrations']);
                $rows = $expanded->mapWithKeys(fn (Game $game) => [$game->id => $this->registrationRows($game)]);
            } catch (PDOException $exception) {
                report($exception);
                $loadFailed = true;
            }
        } else {
            $this->expandedGameIds = [];
        }

        return view('livewire.admin.current-registration', compact('enabled', 'term', 'games', 'rows', 'loadFailed'));
    }
}
