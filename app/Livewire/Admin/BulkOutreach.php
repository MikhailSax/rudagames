<?php

namespace App\Livewire\Admin;

use App\Models\Game;
use App\Models\Product;
use App\Models\Team;
use App\Services\ClientCommunications\ClientOutbox;
use App\Services\Outreach\Audience;
use App\Support\LiteralSubstring;
use App\Support\RussianPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class BulkOutreach extends Component
{
    use WithPagination;

    public string $lifecycleFilter = '';

    public string $activityFilter = '';

    public string $favoriteProductFilter = '';

    public string $gameSearch = '';

    public string $gameMatch = 'any';

    /** @var list<int> */
    #[Locked]
    public array $selectedGameIds = [];

    public string $channel = '';

    use CampaignEditor;

    #[Locked]
    public array $selected = [];

    public function updated(string $property): void
    {
        $this->confirmation = null;
        if ($property === 'reportStatus') {
            $this->resetPage('itemsPage');
        }
        if ($property === 'audience' || ($property === 'channel' && $this->audience !== 'teams')) {
            $this->selected = $this->players = $this->exceptions = $this->choices = [];
            $this->everyone = $this->audience === 'all';
            $this->resetPage('peoplePage');
        }
        if ($property === 'search') {
            $this->resetPage('peoplePage');
        }
        if (str_starts_with($property, 'filters') || $property === 'tab') {
            $this->resetPage('campaignPage');
        }
        if (in_array($property, ['lifecycleFilter', 'activityFilter', 'favoriteProductFilter', 'gameMatch'], true)) {
            $this->refreshSegment();
        }
    }

    public function updatedGameSearch(): void
    {
        $this->resetPage('gameSearchPage');
    }

    /** @return Paginator<int, Game>|null */
    #[Computed]
    public function gameSearchResults(): ?Paginator
    {
        $search = Str::trim($this->gameSearch);
        if ($search === '') {
            return null;
        }

        $query = $this->pastGames();
        $matches = LiteralSubstring::matching($query->getConnection(), $search);

        return $matches($query, 'name')->with('venueRecord')
            ->orderByDesc('played_at')->orderByDesc('id')
            ->simplePaginate(10, pageName: 'gameSearchPage');
    }

    /** @return Collection<int, Game> */
    #[Computed]
    public function selectedGames(): Collection
    {
        return Game::query()->whereKey($this->selectedGameIds)->orderByDesc('played_at')->orderByDesc('id')->get();
    }

    public function toggleGame(int $gameId): void
    {

        if (in_array($gameId, $this->selectedGameIds, true)) {
            $this->selectedGameIds = array_values(array_diff($this->selectedGameIds, [$gameId]));
        } elseif ($this->pastGames()->whereKey($gameId)->exists()) {
            $this->selectedGameIds[] = $gameId;
        } else {
            return;
        }

        $this->refreshSegment();
    }

    #[Computed]
    public function products()
    {
        return Product::orderBy('name')->get();
    }

    #[Computed]
    public function segmentTeams()
    {
        return $this->baseQuery()->orderBy('current_name')->orderBy('id')->paginate(25);
    }

    #[Computed]
    public function selectedCount(): int
    {
        return $this->selectedTeams->filter($this->canSendTo(...))->count();
    }

    #[Computed]
    public function selectedPhoneList(): string
    {
        return $this->selectedTeams->map($this->phoneFor(...))->filter()->unique()->implode(',');
    }

    #[Computed]
    public function selectedTeams(): Collection
    {
        $teams = new Collection;
        foreach ($this->selectedTeamBatches() as $batch) {
            $teams->push(...$batch);
        }

        return $teams->sortBy([['current_name', 'asc'], ['id', 'asc']]);
    }

    public function phoneFor(Team $team): ?string
    {
        return RussianPhone::international($team->phone)
            ?? RussianPhone::international($team->captainParticipant?->phone);
    }

    public function reason(Team $team): ?string
    {
        $captain = $team->captainParticipant;
        if ($captain === null) {
            return 'У команды нет связанного капитана';
        }
        if ($this->channel !== '' && $captain->provider->value !== $this->channel) {
            return 'У капитана другой мессенджер';
        }

        return app(ClientOutbox::class)->problem($captain, 'campaign');
    }

    public function toggle(int $id): void
    {
        if (array_key_exists($id, $this->selected)) {
            unset($this->selected[$id]);

            return;
        }

        $this->selectTeam($this->baseQuery()->findOrFail($id));
    }

    public function selectAll(): void
    {

        $this->selected = [];
        $this->baseQuery()->chunkById(250, function ($teams): void {
            foreach ($teams as $team) {
                $this->selectTeam($team);
            }
        });
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    private function selectTeam(Team $team): void
    {
        if ($this->phoneFor($team) !== null || $this->reason($team) === null) {
            $this->selected[$team->id] = $team->captain_participant_id;
        }
    }

    private function canSendTo(Team $team): bool
    {
        return $this->selected[$team->id] === $team->captain_participant_id && $this->reason($team) === null;
    }

    /** @return iterable<Collection<int, Team>> */
    private function selectedTeamBatches(): iterable
    {
        $ids = array_keys($this->selected);
        sort($ids, SORT_NUMERIC);

        foreach (array_chunk($ids, 250) as $batch) {
            yield $this->baseQuery()->whereIn('teams.id', $batch)->orderBy('id')->get();
        }
    }

    private function baseQuery(): Builder
    {
        return Audience::teams($this->form());
    }

    /** @return Builder<Game> */
    private function pastGames(): Builder
    {
        return Game::query()->notDeleted()->past()->whereNull('cancelled_at');
    }

    private function refreshSegment(): void
    {
        $this->clearSelection();
        $this->resetErrorBag('selected');
        $this->resetPage();
    }

    public function render()
    {
        return view('livewire.admin.bulk-outreach')->layoutData(['title' => 'Рассылки']);
    }
}
