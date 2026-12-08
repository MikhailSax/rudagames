<?php

namespace App\Livewire\Admin;

use App\Models\ClientMessage;
use App\Models\Product;
use App\Models\Team;
use App\Services\ClientCommunications\ClientOutbox;
use Illuminate\Database\Eloquent\Builder;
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
        if (in_array($property, ['lifecycleFilter', 'activityFilter', 'favoriteProductFilter', 'channel'], true)) {
            $this->selected = [];
            $this->resetPage();
        }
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
        if ($this->selected === []) {
            return 0;
        }

        return $this->baseQuery()->whereKey(array_keys($this->selected))->get()->filter(
            fn (Team $team) => $this->selected[$team->id] === $team->captain_participant_id && $this->reason($team) === null
        )->count();
    }

    public function reason(Team $team): ?string
    {
        return $team->captainParticipant === null
            ? 'У команды нет связанного капитана'
            : app(ClientOutbox::class)->problem($team->captainParticipant, 'campaign');
    }

    public function toggle(int $id): void
    {
        if ($this->queuedCount !== null) {
            return;
        }
        if (isset($this->selected[$id])) {
            unset($this->selected[$id]);

            return;
        }

        $team = $this->baseQuery()->findOrFail($id);
        if ($this->reason($team) === null) {
            $this->selected[$id] = $team->captain_participant_id;
        }
    }

    public function selectAll(): void
    {
        if ($this->queuedCount !== null) {
            return;
        }

        $this->selected = [];
        $this->baseQuery()->chunkById(250, function ($teams): void {
            foreach ($teams as $team) {
                if ($this->reason($team) === null) {
                    $this->selected[$team->id] = $team->captain_participant_id;
                }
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
            $this->baseQuery()->whereKey(array_keys($this->selected))->chunkById(250, function ($teams) use (&$count): void {
                foreach ($teams as $team) {
                    if ($this->selected[$team->id] !== $team->captain_participant_id || $this->reason($team) !== null) {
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
            });

            return $count;
        }, attempts: 3);
    }

    public function resetOutreach(): void
    {
        $this->reset(['messageText', 'queuedCount', 'selected']);
        $this->campaign = (string) Str::uuid();
    }

    private function baseQuery(): Builder
    {
        return Team::query()->active()->with('captainParticipant')
            ->when($this->lifecycleFilter !== '', fn (Builder $query) => $query->where('lifecycle_stage', $this->lifecycleFilter))
            ->when($this->activityFilter !== '', fn (Builder $query) => $query->where('activity_status', $this->activityFilter))
            ->when($this->favoriteProductFilter !== '', fn (Builder $query) => $query->where('favorite_product_id', $this->favoriteProductFilter))
            ->when($this->channel !== '', fn (Builder $query) => $query->whereHas('captainParticipant', fn (Builder $captain) => $captain->where('provider', $this->channel)));
    }

    public function render()
    {
        return view('livewire.admin.bulk-outreach')->layoutData(['title' => 'Рассылка']);
    }
}
