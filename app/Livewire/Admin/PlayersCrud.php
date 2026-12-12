<?php

namespace App\Livewire\Admin;

use App\Models\Game;
use App\Models\Participant;
use App\Models\Player;
use App\Models\RegistrationDelivery;
use App\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class PlayersCrud extends Component
{
    use WithPagination;

    protected $paginationTheme = 'tailwind';

    public string $search = '';

    #[Url(as: 'view')]
    public string $view = 'players';

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $deletingAccountId = null;

    public string $name = '';

    public string $phone = '';

    // Привязка игрока к командам
    public array $selectedTeamIds = [];

    public string $teamSearch = '';

    public string $participantSearch = '';

    public function mount(): void
    {
        if ($playerId = request()->integer('player')) {
            $this->edit($playerId);
        }
    }

    /** @return Collection<int, Participant> */
    #[Computed]
    public function linkedParticipants(): Collection
    {
        return Player::find($this->editingId)?->participants()->orderBy('id')->get() ?? collect();
    }

    /** @return Collection<int, Participant> */
    #[Computed]
    public function matchingParticipants(): Collection
    {
        $search = mb_substr(trim($this->participantSearch), 0, 100);
        if ($search === '' || $this->editingId === null) {
            return collect();
        }

        return Participant::query()->whereNull('player_id')->where(function ($query) use ($search): void {
            $query->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%");
            if (ctype_digit($search) && strlen($search) < 19) {
                $query->orWhere('id', (int) $search);
            }
        })->orderBy('id')->limit(20)->get();
    }

    public function linkParticipant(int $id): void
    {
        $player = Player::findOrFail($this->editingId);
        $this->resetErrorBag('participantLink');
        if (Participant::query()->whereKey($id)->whereNull('player_id')->update(['player_id' => $player->id]) !== 1) {
            $this->addError('participantLink', 'Аккаунт уже связан с карточкой или больше недоступен.');
        }
        unset($this->linkedParticipants, $this->matchingParticipants);
    }

    public function unlinkParticipant(int $id): void
    {
        Player::findOrFail($this->editingId)->participants()->whereKey($id)->update(['player_id' => null]);
        $this->resetErrorBag('participantLink');
        unset($this->linkedParticipants, $this->matchingParticipants);
    }

    #[Computed]
    public function accounts()
    {
        $search = mb_substr(trim($this->search), 0, 100);

        return Participant::query()->with('player:id,name')
            ->when($search !== '', fn ($accounts) => $accounts->where(function ($query) use ($search): void {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
                if (ctype_digit($search) && strlen($search) < 19) {
                    $query->orWhere('id', (int) $search);
                }
            }))
            ->latest('id')->paginate(20, pageName: 'accountsPage');
    }

    #[Computed]
    public function deletingAccount(): ?Participant
    {
        return $this->deletingAccountId === null ? null : Participant::query()
            ->with('teams:id,captain_participant_id,current_name')
            ->withCount(['registrations' => fn ($registrations) => $registrations->whereNull('cancelled_at')
                ->whereHas('game', fn ($game) => $game->whereNull('cancelled_at')->upcoming())])
            ->find($this->deletingAccountId);
    }

    public function confirmAccountDeletion(int $id): void
    {
        $this->deletingAccountId = Participant::query()->findOrFail($id)->id;
        unset($this->deletingAccount);
        $this->modal('delete-player-account')->show();
    }

    public function deleteAccount(): void
    {
        abort_if($this->deletingAccountId === null, 404);

        $paths = DB::transaction(function (): array {
            $account = Participant::query()->lockForUpdate()->find($this->deletingAccountId);
            if ($account === null) {
                return [];
            }

            $paths = $account->clientMessages()->whereNotNull('photos')->pluck('photos')
                ->collapse()
                ->filter(fn (array $photo) => ($photo['type'] ?? null) === 'local' && is_string($photo['path'] ?? null))
                ->pluck('path')->unique()->all();

            // Older deliveries used the registration author when no recipient was recorded.
            RegistrationDelivery::query()->whereNull('recipient_id')
                ->whereHas('registration', fn ($registration) => $registration->where('participant_id', $account->id))
                ->delete();
            $account->delete();

            return $paths;
        }, attempts: 3);

        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }

        $this->deletingAccountId = null;
        $this->resetPage('accountsPage');
        unset($this->accounts, $this->linkedParticipants, $this->matchingParticipants, $this->deletingAccount);
        $this->modal('delete-player-account')->close();
        session()->flash('playerAccountStatus', 'Аккаунт удалён. Теперь можно заново войти через этот мессенджер.');
    }

    #[Computed]
    public function players()
    {
        return Player::query()
            ->withCount('teams')
            ->addSelect([
                'last_game_at' => Game::query()
                    ->selectRaw('MAX(games.played_at)')
                    ->join('game_participations', 'game_participations.game_id', '=', 'games.id')
                    ->join('team_player', 'team_player.team_id', '=', 'game_participations.team_id')
                    ->whereColumn('team_player.player_id', 'players.id'),
            ])
            ->withCasts(['last_game_at' => 'datetime'])
            ->when($this->search !== '', function ($q) {
                $q->where(function ($q2) {
                    $q2->where('name', 'like', "%{$this->search}%")
                        ->orWhere('phone', 'like', "%{$this->search}%");
                });
            })
            ->orderBy('name')
            ->paginate(20);
    }

    #[Computed]
    public function availableTeams()
    {
        return Team::query()
            ->when($this->teamSearch !== '', fn ($q) => $q->where('current_name', 'like', "%{$this->teamSearch}%"))
            ->orderBy('current_name')
            ->limit(30)
            ->get();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
        $this->resetPage('accountsPage');
    }

    public function create(): void
    {
        $this->resetForm();
        $this->modal('player-form')->show();
    }

    public function edit(int $id): void
    {
        $player = Player::with('teams')->findOrFail($id);
        $this->resetForm();

        $this->editingId = $player->id;
        $this->name = $player->name ?? '';
        $this->phone = $player->phone ?? '';
        $this->selectedTeamIds = $player->teams->pluck('id')->toArray();

        $this->resetErrorBag();
        $this->modal('player-form')->show();
    }

    public function save(): void
    {
        $this->validate([
            'name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:32',
        ]);

        $normalizedPhone = $this->phone !== '' ? preg_replace('/\D/', '', $this->phone) : null;

        if ($normalizedPhone) {
            $exists = Player::where('phone', $normalizedPhone)
                ->when($this->editingId, fn ($q) => $q->where('id', '!=', $this->editingId))
                ->exists();

            if ($exists) {
                $this->addError('phone', 'Игрок с таким телефоном уже существует.');

                return;
            }
        }

        $data = [
            'name' => $this->name ?: null,
            'phone' => $normalizedPhone,
        ];

        if ($this->editingId) {
            $player = Player::findOrFail($this->editingId);
            $player->update($data);
        } else {
            $player = Player::create($data);
        }

        $player->teams()->sync($this->selectedTeamIds);

        $this->modal('player-form')->close();
        $this->resetForm();
    }

    public function delete(int $id): void
    {
        Player::findOrFail($id)->delete();
    }

    public function toggleTeam(int $teamId): void
    {
        if (in_array($teamId, $this->selectedTeamIds, true)) {
            $this->selectedTeamIds = array_values(array_diff($this->selectedTeamIds, [$teamId]));
        } else {
            $this->selectedTeamIds[] = $teamId;
        }
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->name = '';
        $this->phone = '';
        $this->selectedTeamIds = [];
        $this->teamSearch = '';
        $this->participantSearch = '';
        $this->resetErrorBag();
    }

    public function render()
    {
        return view('livewire.admin.players-crud')
            ->layoutData(['title' => 'Игроки']);
    }
}
