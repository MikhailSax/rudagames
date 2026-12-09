<?php

namespace App\Livewire\Admin;

use App\Models\ClientMessage;
use App\Models\Game;
use App\Models\Product;
use App\Models\Team;
use App\Services\ClientCommunications\ClientOutbox;
use App\Support\LiteralSubstring;
use App\Support\RussianPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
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

    public string $messageText = '';

    #[Locked]
    public array $selected = [];

    #[Locked]
    public string $campaign;

    #[Locked]
    public ?int $queuedCount = null;

    public function mount(): void
    {
        $this->campaign = (string) Str::uuid();
    }

    public function updated(string $property): void
    {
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
        if ($this->queuedCount !== null) {
            return;
        }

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
        if ($this->queuedCount !== null) {
            return;
        }
        if (array_key_exists($id, $this->selected)) {
            unset($this->selected[$id]);

            return;
        }

        $this->selectTeam($this->baseQuery()->findOrFail($id));
    }

    public function selectAll(): void
    {
        if ($this->queuedCount !== null) {
            return;
        }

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

    public function send(): void
    {
        if ($this->queuedCount !== null) {
            return;
        }

        $this->messageText = trim($this->messageText);
        $this->validate(['messageText' => 'required|string|min:3|max:3000', 'channel' => 'in:,telegram,vk']);
        if ($this->selectedCount === 0) {
            $this->addError('selected', 'Выберите команды с доступными получателями.');

            return;
        }

        $this->queuedCount = DB::transaction(function (): int {
            $count = 0;
            foreach ($this->selectedTeamBatches() as $teams) {
                foreach ($teams as $team) {
                    if (! $this->canSendTo($team)) {
                        continue;
                    }

                    $body = strtr($this->messageText, ['{name}' => $team->current_name, '{team}' => $team->current_name]);
                    if ($body === $this->messageText && ! str_contains($body, $team->current_name)) {
                        $body = "«{$team->current_name}»\n".$body;
                    }
                    ClientMessage::firstOrCreate(
                        ['event_key' => "campaign:{$this->campaign}:{$team->id}:{$team->captain_participant_id}"],
                        ['participant_id' => $team->captain_participant_id, 'team_id' => $team->id,
                            'staff_id' => auth('web')->id(), 'kind' => 'campaign', 'body' => $body,
                            'occurred_at' => now('UTC'), 'next_attempt_at' => now('UTC')],
                    );
                    $count++;
                }
            }

            return $count;
        }, attempts: 3);
    }

    public function resetOutreach(): void
    {
        $this->reset(['messageText', 'queuedCount', 'selected']);
        $this->campaign = (string) Str::uuid();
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
        $query = Team::query()->active()->with('captainParticipant')
            ->when($this->lifecycleFilter !== '', fn (Builder $query) => $query->where('lifecycle_stage', $this->lifecycleFilter))
            ->when($this->activityFilter !== '', fn (Builder $query) => $query->where('activity_status', $this->activityFilter))
            ->when($this->favoriteProductFilter !== '', fn (Builder $query) => $query->where('favorite_product_id', $this->favoriteProductFilter));

        if ($this->selectedGameIds === []) {
            return $query;
        }

        $games = $this->pastGames()->whereKey($this->selectedGameIds)->select('id');
        $attended = fn (Builder $participations) => $participations->whereIn('game_id', $games)->where('players_count', '>', 0);

        return $this->gameMatch === 'all'
            ? $query->whereHas('participations', $attended, '=', count($this->selectedGameIds))
            : $query->whereHas('participations', $attended);
    }

    /** @return Builder<Game> */
    private function pastGames(): Builder
    {
        return Game::query()->past()->whereNull('cancelled_at');
    }

    private function refreshSegment(): void
    {
        $this->clearSelection();
        $this->resetErrorBag('selected');
        $this->resetPage();
    }

    public function render()
    {
        return view('livewire.admin.bulk-outreach')->layoutData(['title' => 'Рассылка']);
    }
}
