<?php

namespace App\Livewire\Admin;

use App\Models\Game;
use App\Models\GameCategory;
use App\Models\Product;
use App\Models\Venue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class GamesCrud extends Component
{
    use WithPagination;

    protected $paginationTheme = 'tailwind';

    public string $search = '';

    public ?int $productFilter = null;

    public string $timeFilter = 'all'; // all | upcoming | past

    #[Locked]
    public bool $showCurrentRegistration = false;

    public ?int $editingId = null;

    // --- Поля создания/редактирования игры ---
    public ?int $product_id = null;

    public ?int $category_id = null;

    public string $name = '';

    public string $played_at = '';

    #[Locked]
    public ?string $originalPlayedAt = null;

    public ?int $venue_id = null;

    public ?string $legacyVenue = null;

    public string $cost = '';

    // --- Поля финансов (Модуль 2, вносятся вручную после игры) ---
    public ?int $financeGameId = null;

    public string $actual_revenue = '';

    public string $actual_expenses = '';

    public bool $financeItemized = false;

    public bool $revenueItemized = false;

    public function mount(): void
    {
        $this->showCurrentRegistration = request()->query('tab') === 'registration';
    }

    #[Computed]
    public function games()
    {
        return Game::query()
            ->with(['product', 'category', 'venueRecord'])
            ->withCount(['participations', 'expenses', 'websiteRegistrations'])
            ->withExists('incomes')
            ->withAvg('participations', 'players_count')
            ->when($this->search !== '', fn ($q) => $q->where('name', 'like', "%{$this->search}%"))
            ->when($this->productFilter, fn ($q) => $q->where('product_id', $this->productFilter))
            ->when($this->timeFilter === 'upcoming', fn ($q) => $q->upcoming())
            ->when($this->timeFilter === 'past', fn ($q) => $q->past())
            ->orderByDesc('played_at')
            ->paginate(20);
    }

    #[Computed]
    public function products()
    {
        return Product::orderBy('name')->get();
    }

    /** @return Collection<int, Venue> */
    #[Computed]
    public function venues(): Collection
    {
        return Venue::orderBy('name')->orderBy('id')->get();
    }

    #[Computed]
    public function categoriesForSelectedProduct()
    {
        if (! $this->product_id) {
            return collect();
        }

        return GameCategory::where('product_id', $this->product_id)->orderBy('name')->get();
    }

    public function updatedProductId(): void
    {
        // При смене продукта сбрасываем выбранную категорию — она могла принадлежать другому продукту
        $this->category_id = null;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingProductFilter(): void
    {
        $this->resetPage();
    }

    public function updatingTimeFilter(): void
    {
        $this->resetPage();
    }

    // --- CRUD игры ---

    public function create(): void
    {
        $this->resetForm();
        $this->modal('game-form')->show();
    }

    public function edit(int $id): void
    {
        $game = Game::findOrFail($id);

        $this->editingId = $game->id;
        $this->product_id = $game->product_id;
        $this->category_id = $game->category_id;
        $this->name = $game->name;
        $this->played_at = $game->played_at->format('Y-m-d\TH:i:s');
        $this->originalPlayedAt = $game->played_at->toDateTimeString();
        $this->venue_id = $game->venue_id;
        $this->legacyVenue = $game->venueName();
        $this->cost = $game->cost !== null ? (string) $game->cost : '';

        $this->resetErrorBag();
        $this->modal('game-form')->show();
    }

    public function save(): void
    {
        $this->validate([
            'product_id' => 'required|integer|exists:products,id',
            'category_id' => 'required|integer|exists:game_categories,id',
            'name' => 'required|string|max:255',
            'played_at' => 'required|date',
            'venue_id' => $this->editingId ? 'nullable|integer|exists:venues,id' : 'required|integer|exists:venues,id',
            'cost' => 'nullable|numeric|min:0',
        ], [
            'venue_id.required' => 'Выберите площадку.',
            'venue_id.exists' => 'Выбранная площадка больше недоступна.',
        ]);

        $game = $this->editingId ? Game::findOrFail($this->editingId) : new Game;
        $venue = $this->venue_id === null ? null : Venue::findOrFail($this->venue_id);

        $data = [
            'product_id' => $this->product_id,
            'category_id' => $this->category_id,
            'name' => $this->name,
            'played_at' => Carbon::parse($this->played_at),
            'venue_id' => $venue?->id,
            'venue' => $venue->name ?? $game->venue,
            'cost' => $this->cost !== '' ? $this->cost : null,
        ];

        if ($game->exists) {
            $previousNotice = $game->notice_draft['id'] ?? null;
            $game->updateSchedule($data, $this->originalPlayedAt);
            $game->refresh();
            if (($game->notice_draft['id'] ?? null) !== $previousNotice && $game->activeWebsiteRegistrations()->exists()) {
                $this->redirectRoute('admin.games.show', $game, navigate: true);
            }
        } else {
            $game->fill($data)->save();
        }

        $this->modal('game-form')->close();
        $this->resetForm();
    }

    public function delete(int $id): void
    {
        $game = Game::findOrFail($id);
        if (! $game->removeFromSchedule() && $game->fresh()?->cancelled_at !== null) {
            $this->redirectRoute('admin.games.show', $game, navigate: true);
        }
    }

    // --- Модуль 2: ручной ввод финансов после игры ---

    public function openFinance(int $id): void
    {
        $game = Game::findOrFail($id);

        $this->financeGameId = $game->id;
        $this->actual_revenue = $game->actual_revenue !== null ? (string) $game->actual_revenue : '';
        $this->actual_expenses = $game->actual_expenses !== null ? (string) $game->actual_expenses : '';
        $this->financeItemized = $game->expenses()->exists();
        $this->revenueItemized = $game->hasItemizedRevenue();

        $this->resetErrorBag();
        $this->modal('finance-form')->show();
    }

    public function saveFinance(): void
    {
        $this->validate([
            'actual_revenue' => $this->revenueItemized ? 'nullable' : 'required|numeric|min:0',
            'actual_expenses' => $this->financeItemized ? 'nullable' : 'required|numeric|min:0',
        ]);

        // Выручка и расходы, внесённые по статьям, считаются сами — их здесь не перезаписываем
        Game::findOrFail($this->financeGameId)->saveFinances(
            $this->revenueItemized ? null : $this->actual_revenue,
            $this->financeItemized ? null : $this->actual_expenses,
        );

        $this->modal('finance-form')->close();
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->product_id = null;
        $this->category_id = null;
        $this->name = '';
        $this->played_at = '';
        $this->originalPlayedAt = null;
        $this->venue_id = null;
        $this->legacyVenue = null;
        $this->cost = '';
        $this->resetErrorBag();
    }

    public function render()
    {
        return view('livewire.admin.games-crud')
            ->layoutData(['title' => 'Игры']);
    }
}
