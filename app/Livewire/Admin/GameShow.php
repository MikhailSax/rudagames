<?php

namespace App\Livewire\Admin;

use App\Models\ClientMessage;
use App\Models\ExpenseCategory;
use App\Models\Game;
use App\Models\GameCategory;
use App\Models\GameParticipation;
use App\Models\GameRegistration;
use App\Models\MessageScenario;
use App\Models\Product;
use App\Models\RudaRegistration;
use App\Models\Team;
use App\Models\User;
use App\Models\Venue;
use App\Services\ClientCommunications\AfterGameMessages;
use App\Services\ClientCommunications\AttendanceReport;
use App\Services\ClientCommunications\GameNotices;
use App\Services\GameFeedbackReadiness;
use App\Services\PlayedGames;
use App\Support\RussianPhone;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class GameShow extends Component
{
    public Game $game;

    // --- Редактирование основной информации ---
    public ?int $product_id = null;

    public ?int $category_id = null;

    public string $name = '';

    public string $played_at = '';

    #[Locked]
    public ?string $originalPlayedAt = null;

    #[Locked]
    public ?string $reviewPlayedAt = null;

    public ?int $venue_id = null;

    public string $cost = '';

    // --- Финансы (Модуль 2, вносятся вручную после игры) ---
    public string $actual_revenue = '';

    public string $actual_expenses = '';

    public ?int $expenseCategoryId = null;

    public string $expenseAmount = '';

    public string $expenseComment = '';

    // --- Добавление команды в игру ---
    public string $teamSearch = '';

    public ?int $addTeamId = null;

    public string $addPlayersCount = '';

    public string $addRevenue = '';

    #[Locked]
    public ?int $editingWebsiteRegistrationId = null;

    public string $websiteRegistrationPlayers = '';

    public ?string $attendanceStatus = null;

    public string $gameNoticeText = '';

    public bool $includeUnsubscribed = true;

    #[Locked]
    public ?string $gameNoticeKey = null;

    #[Locked]
    public ?string $gameNoticeRevision = null;

    /** @var array{recipients: list<int>, unavailable: list<string>, unsubscribed: int}|null */
    #[Locked]
    public ?array $gameNoticePreview = null;

    public ?string $gameNoticeStatus = null;

    public ?int $readinessScenarioId = null;

    public ?int $readinessRowId = null;

    public function mount(): void
    {
        $this->game->load(['product', 'category', 'venueRecord']);
        $review = request()->query('review_played_at');
        $this->reviewPlayedAt = is_string($review) ? $review : null;
        $this->fillEditForm();
        $this->fillFinanceForm();
    }

    #[Computed]
    public function products()
    {
        return Product::orderBy('name')->get();
    }

    /** @return EloquentCollection<int, Venue> */
    #[Computed]
    public function venues(): EloquentCollection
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

    #[Computed]
    public function participations()
    {
        return GameParticipation::with('team')
            ->where('game_id', $this->game->id)
            ->orderByDesc('revenue')
            ->get();
    }

    #[Computed]
    public function reportRows()
    {
        return $this->game->participations()->whereNotNull('report_confirmed_at')
            ->with(['team.captainParticipant', 'websiteRegistration.participant'])->orderBy('team_name_at_time')->get();
    }

    #[Computed]
    public function afterGameScenarios()
    {
        return MessageScenario::query()->where('event', MessageScenario::AFTER_GAME)->where('enabled', true)
            ->when(! app(PlayedGames::class)->covers($this->game),
                fn ($query) => $query->where(fn ($scenario) => $scenario->whereNull('default_key')
                    ->orWhere('default_key', '!=', MessageScenario::FEEDBACK_DEFAULT)))
            ->orderBy('id')->get()->filter(fn (MessageScenario $scenario) => $scenario->scheduledAt($this->game)?->lte(now('UTC')));
    }

    #[Computed]
    public function readinessScenarios(): EloquentCollection
    {
        return MessageScenario::query()->where('event', MessageScenario::AFTER_GAME)->orderBy('id')->get();
    }

    #[Computed]
    public function readiness(): array
    {
        $scenarios = $this->readinessScenarios;
        $scenario = $scenarios->find($this->readinessScenarioId)
            ?? $scenarios->firstWhere('default_key', MessageScenario::FEEDBACK_DEFAULT)
            ?? $scenarios->first();

        return app(GameFeedbackReadiness::class)->forGame($this->game, $this->reportRows, $scenario, $this->readinessRowId)
            + ['scenario_id' => $scenario?->id];
    }

    public function toggleReadinessDetails(int $rowId): void
    {
        $this->readinessRowId = $this->readinessRowId === $rowId ? null : $rowId;
    }

    public function selectReadinessScenario(int $scenarioId): void
    {
        abort_unless($this->readinessScenarios->contains('id', $scenarioId), 404);
        $this->readinessScenarioId = $scenarioId;
        unset($this->readiness);
    }

    public function confirmAttendance(AttendanceReport $reports): void
    {
        abort_if($this->game->isUpcoming() || $this->game->cancelled_at !== null, 422);
        $reports->confirm($this->game, $this->game->participations()->pluck('id')->all());
        $this->game->refresh();
        $this->attendanceStatus = 'Отчёт подтверждён.';
        unset($this->reportRows, $this->afterGameScenarios, $this->readiness);
    }

    public function matchReportRow(int $rowId, string $registrationId, AttendanceReport $reports): void
    {
        abort_unless($registrationId === '' || ctype_digit($registrationId), 422);
        $reports->match($this->game, $rowId, $registrationId === '' ? null : (int) $registrationId);
        $this->resetErrorBag('report_match');
        unset($this->reportRows, $this->readiness);
    }

    public function queueAfterGame(int $scenarioId, AfterGameMessages $messages): void
    {
        $this->game->refresh();
        $scenario = MessageScenario::query()->where('event', MessageScenario::AFTER_GAME)->where('enabled', true)->findOrFail($scenarioId);
        $queued = $messages->queue($this->game, $scenario, manual: true);
        unset($this->readiness);
        $this->attendanceStatus = $queued > 0 ? 'Сообщений в очереди: '.$queued : 'Нет получателей для отправки по этому сценарию.';
    }

    /** @return EloquentCollection<int, GameRegistration> */
    #[Computed]
    public function websiteRegistrations(): EloquentCollection
    {
        return $this->game->websiteRegistrations()->with(['participant', 'team.captainParticipant', 'deliveries.recipient'])->oldest('id')->get();
    }

    #[Computed]
    public function websitePlayersCount(): int
    {
        return $this->game->cancelled_at === null
            ? $this->websiteRegistrations()->whereNull('cancelled_at')->sum('players_count')
            : 0;
    }

    public function editWebsiteRegistration(int $registrationId): void
    {
        $registration = $this->game->websiteRegistrations()->findOrFail($registrationId);
        $this->editingWebsiteRegistrationId = $registration->id;
        $this->websiteRegistrationPlayers = (string) $registration->players_count;
        $this->resetErrorBag();
        $this->modal('edit-website-registration')->show();
    }

    public function saveWebsiteRegistration(): void
    {
        $this->validate([
            'websiteRegistrationPlayers' => 'required|integer|min:1|max:'.GameRegistration::MAX_PLAYERS,
        ], ['websiteRegistrationPlayers.*' => 'Укажите целое число игроков от 1 до '.GameRegistration::MAX_PLAYERS.'.']);

        $this->game->websiteRegistrations()->whereKey($this->editingWebsiteRegistrationId)
            ->update(['players_count' => (int) $this->websiteRegistrationPlayers]);

        unset($this->websiteRegistrations, $this->websitePlayersCount);
        $this->modal('edit-website-registration')->close();
    }

    public function setWebsiteRegistrationCancelled(int $registrationId, bool $cancelled): void
    {
        $this->resetErrorBag('websiteRegistration');

        $error = DB::transaction(function () use ($registrationId, $cancelled): ?string {
            $game = Game::query()->lockForUpdate()->findOrFail($this->game->id);
            if (! $cancelled && ! $game->isOpenForRegistration()) {
                return 'Восстановить заявку можно до начала игры, если игра не отменена.';
            }

            $registration = $game->websiteRegistrations()->lockForUpdate()->findOrFail($registrationId);
            if (! $cancelled && $registration->team_id !== null && $game->activeWebsiteRegistrations()
                ->where('team_id', $registration->team_id)->whereKeyNot($registrationId)->lockForUpdate()->first() !== null) {
                return 'У команды уже есть другая действующая заявка на эту игру.';
            }
            $registration->forceFill(['cancelled_at' => $cancelled ? now() : null])->save();

            return null;
        }, attempts: 3);

        if ($error !== null) {
            $this->addError('websiteRegistration', $error);
        }

        unset($this->websiteRegistrations, $this->websitePlayersCount);
    }

    public function restoreGame(): void
    {
        DB::transaction(function (): void {
            Game::query()->whereKey($this->game->id)->upcoming()->whereNotNull('cancelled_at')->lockForUpdate()->first()
                ?->update(['cancelled_at' => null, 'cancellation_reason' => null]);
        }, attempts: 3);
        $this->game->refresh();
        unset($this->websitePlayersCount);
    }

    public function openGameNotice(): void
    {
        $draft = $this->game->refresh()->notice_draft;
        if ($draft !== null && ClientMessage::where('game_id', $this->game->id)->where('game_notice_revision', $draft['id'])->exists()) {
            $draft = null;
        }
        $this->gameNoticeRevision = $draft['id'] ?? null;
        $this->gameNoticeKey = $this->gameNoticeRevision ?? (string) Str::uuid();
        $this->gameNoticeText = $draft['body'] ?? '';
        $this->gameNoticePreview = null;
        $this->gameNoticeStatus = null;
        $this->includeUnsubscribed = true;
        $this->resetErrorBag('gameNoticeText');
        $this->modal('game-notice')->show();
    }

    public function updatedIncludeUnsubscribed(): void
    {
        $this->gameNoticePreview = null;
    }

    public function updatedGameNoticeText(): void
    {
        $this->gameNoticePreview = null;
    }

    public function previewGameNotice(GameNotices $notices): void
    {
        abort_if($this->gameNoticeKey === null, 422);
        $this->gameNoticeText = trim($this->gameNoticeText);
        $this->validate(['gameNoticeText' => 'required|string|max:2500']);
        $this->gameNoticePreview = $notices->preview($this->game->fresh(), $this->includeUnsubscribed);
    }

    public function sendGameNotice(GameNotices $notices): void
    {
        abort_if($this->gameNoticeKey === null || empty($this->gameNoticePreview['recipients']), 422);
        $staff = auth('web')->user();
        abort_unless($staff instanceof User, 403);
        $count = $notices->queue(
            $this->game, $this->gameNoticeKey, $this->gameNoticeRevision, $this->gameNoticeText,
            $this->includeUnsubscribed, $this->gameNoticePreview['recipients'], $staff->id,
        );
        if ($count === null) {
            $this->gameNoticePreview = null;
            $this->addError('gameNoticeText', 'Расписание изменилось. Откройте сообщение заново.');

            return;
        }
        $this->gameNoticeStatus = $count > 0 ? 'Сообщений в очереди · '.$count : 'Список изменился. Доступных получателей нет.';
        $this->gameNoticePreview = null;
        $this->gameNoticeKey = null;
        $this->modal('game-notice')->close();
    }

    // Заявки из вебхука Руды teamRegistered. Участия появляются после statisticsSubmitted.
    #[Computed]
    public function registrations()
    {
        return RudaRegistration::with('team.captainParticipant')
            ->where('game_id', $this->game->id)
            ->orderBy('created_at')
            ->get();
    }

    #[Computed]
    public function registrationPhoneList(): string
    {
        return $this->formatPhoneList($this->registrations
            ->map(fn (RudaRegistration $registration): ?string => $registration->smsPhone()));
    }

    public function setRudaRegistrationCancelled(int $registrationId, bool $cancelled): void
    {
        abort_unless(auth('web')->check(), 403);
        DB::transaction(function () use ($registrationId, $cancelled): void {
            $game = Game::query()->lockForUpdate()->findOrFail($this->game->id);
            abort_unless($game->isOpenForRegistration(), 422);
            $game->rudaRegistrations()->lockForUpdate()->findOrFail($registrationId)
                ->update(['cancelled_at' => $cancelled ? now() : null]);
        }, attempts: 3);

        unset($this->registrations, $this->registrationPhoneList);
    }

    #[Computed]
    public function participationPhoneList(): string
    {
        return $this->formatPhoneList($this->participations
            ->map(fn (GameParticipation $participation): ?string => RussianPhone::international($participation->team?->phone)));
    }

    // Доходы сверх билетов (страница «Доходы», категория «по играм»)
    #[Computed]
    public function gameIncomes()
    {
        return $this->game->incomes()->with('category')->orderBy('id')->get();
    }

    // Выручка считается сама, если есть билеты из Руды или доходы по игре
    #[Computed]
    public function revenueItemized(): bool
    {
        return $this->game->hasItemizedRevenue();
    }

    #[Computed]
    public function gameExpenses()
    {
        return $this->game->expenses()->with('category')->orderBy('id')->get();
    }

    /** @return EloquentCollection<int, ExpenseCategory> */
    #[Computed]
    public function gameExpenseCategories(): EloquentCollection
    {
        return ExpenseCategory::where('group', ExpenseCategory::GROUP_GAME)->orderBy('name')->get();
    }

    #[Computed]
    public function avgCheck(): ?float
    {
        if ($this->game->actual_revenue === null) {
            return null;
        }

        $count = $this->participations->count();

        return $count > 0 ? round((float) $this->game->actual_revenue / $count, 2) : null;
    }

    #[Computed]
    public function avgTeamSize(): ?float
    {
        $avg = $this->participations->avg('players_count');

        return $avg !== null ? round((float) $avg, 2) : null;
    }

    public function updatedProductId(): void
    {
        // При смене продукта сбрасываем выбранную категорию — она могла принадлежать другому продукту
        $this->category_id = null;
    }

    // --- Редактирование основной информации ---

    public function openEdit(): void
    {
        $this->fillEditForm();
        $this->resetErrorBag();
        $this->modal('edit-game')->show();
    }

    public function openDateReview(): void
    {
        if ($this->reviewPlayedAt !== $this->game->fresh()?->played_at->toDateTimeString()) {
            $this->addError('date_review', 'Дата игры изменилась после сверки. Проверьте текущее время в карточке.');

            return;
        }

        $this->openEdit();
        $this->originalPlayedAt = $this->reviewPlayedAt;
    }

    public function saveEdit(): void
    {
        $this->validate([
            'product_id' => 'required|integer|exists:products,id',
            'category_id' => 'required|integer|exists:game_categories,id',
            'name' => 'required|string|max:255',
            'played_at' => 'required|date',
            'venue_id' => 'nullable|integer|exists:venues,id',
            'cost' => 'nullable|numeric|min:0',
        ], [
            'venue_id.exists' => 'Выбранная площадка больше недоступна.',
        ]);

        $venue = $this->venue_id === null ? null : Venue::findOrFail($this->venue_id);

        $this->game->updateSchedule([
            'product_id' => $this->product_id,
            'category_id' => $this->category_id,
            'name' => $this->name,
            'played_at' => Carbon::parse($this->played_at),
            'venue_id' => $venue?->id,
            'venue' => $venue->name ?? $this->game->venue,
            'cost' => $this->cost !== '' ? $this->cost : null,
        ], $this->originalPlayedAt);

        $this->game->refresh()->load(['product', 'category', 'venueRecord']);
        $this->modal('edit-game')->close();
    }

    // --- Модуль 2: ручной ввод финансов после игры ---

    public function openFinance(): void
    {
        $this->fillFinanceForm();
        $this->resetErrorBag();
        $this->modal('finance-form')->show();
    }

    public function saveFinance(): void
    {
        // Выручка и расходы, внесённые по статьям, считаются сами — вручную меняем только остальное
        $expensesItemized = $this->gameExpenses->isNotEmpty();
        $revenueItemized = $this->revenueItemized;

        $this->validate([
            'actual_revenue' => $revenueItemized ? 'nullable' : 'required|numeric|min:0',
            'actual_expenses' => $expensesItemized ? 'nullable' : 'required|numeric|min:0',
        ]);

        $this->game->saveFinances(
            $revenueItemized ? null : $this->actual_revenue,
            $expensesItemized ? null : $this->actual_expenses,
        );

        $this->game->refresh();
        $this->modal('finance-form')->close();
    }

    public function openExpense(): void
    {
        $this->reset('expenseCategoryId', 'expenseAmount', 'expenseComment');
        $this->resetValidation(['expenseCategoryId', 'expenseAmount', 'expenseComment']);
        $this->modal('game-expense-form')->show();
    }

    public function saveExpense(): void
    {
        $this->validate([
            'expenseCategoryId' => ['required', Rule::exists(ExpenseCategory::class, 'id')->where('group', ExpenseCategory::GROUP_GAME)],
            'expenseAmount' => 'required|numeric|min:0.01|max:9999999999.99',
            'expenseComment' => 'nullable|string|max:255',
        ], [], [
            'expenseCategoryId' => 'подкатегория',
            'expenseAmount' => 'сумма',
            'expenseComment' => 'комментарий',
        ]);

        DB::transaction(function () {
            $game = Game::query()->lockForUpdate()->findOrFail($this->game->id);

            $game->expenses()->create([
                'expense_category_id' => $this->expenseCategoryId,
                'amount' => $this->expenseAmount,
                'spent_on' => $game->played_at->toDateString(),
                'comment' => $this->expenseComment === '' ? null : $this->expenseComment,
            ]);
        });

        $this->game->refresh();
        unset($this->gameExpenses);
        $this->reset('expenseCategoryId', 'expenseAmount', 'expenseComment');
        $this->modal('game-expense-form')->close();
    }

    // --- Состав игры: добавить / удалить команду ---

    // Команды для выбора: поиск по названию, капитану или телефону; уже участвующие не показываем
    #[Computed]
    public function teamOptions()
    {
        $search = mb_strtolower(trim($this->teamSearch));
        $digits = preg_replace('/\D/', '', $search);

        // Фильтруем в PHP: LIKE в SQLite не умеет без учёта регистра для кириллицы
        return Team::query()
            ->when($this->game->isUpcoming(), fn ($query) => $query->active())
            ->whereNotIn('id', $this->participations->pluck('team_id'))
            ->orderByDesc('last_game_at')
            ->orderBy('current_name')
            ->get(['id', 'current_name', 'captain_name', 'phone'])
            ->when($search !== '', fn ($teams) => $teams->filter(fn (Team $team) => str_contains(mb_strtolower($team->current_name), $search)
                || str_contains(mb_strtolower((string) $team->captain_name), $search)
                || ($digits !== '' && str_contains((string) $team->phone, $digits))))
            ->take(30)
            ->values();
    }

    public function openAddTeam(): void
    {
        $this->teamSearch = '';
        $this->addTeamId = null;
        $this->addPlayersCount = '';
        $this->addRevenue = '';
        $this->resetErrorBag();
        $this->modal('add-team')->show();
    }

    public function selectTeam(int $teamId): void
    {
        $this->addTeamId = $teamId;
    }

    // Выручка по умолчанию = игроки × цена билета игры
    public function updatedAddPlayersCount(): void
    {
        if ($this->game->cost !== null && is_numeric($this->addPlayersCount)) {
            $this->addRevenue = (string) ((int) $this->addPlayersCount * (float) $this->game->cost);
        }
    }

    public function addTeam(): void
    {
        $this->validate([
            'addTeamId' => 'required|integer|exists:teams,id',
            'addPlayersCount' => 'required|integer|min:0|max:255',
            'addRevenue' => 'required|numeric|min:0',
        ], [], [
            'addTeamId' => 'команда',
            'addPlayersCount' => 'игроков',
            'addRevenue' => 'выручка',
        ]);

        $created = DB::transaction(function (): bool {
            $game = Game::query()->lockForUpdate()->findOrFail($this->game->id);
            if ($game->participations()->where('team_id', $this->addTeamId)->exists()) {
                $this->addError('addTeamId', 'Эта команда уже есть в игре.');

                return false;
            }

            $team = Team::query()->when($game->isUpcoming(), fn ($query) => $query->active())->findOrFail($this->addTeamId);
            $game->participations()->create([
                'team_id' => $team->id,
                'team_name_at_time' => $team->current_name,
                'players_count' => (int) $this->addPlayersCount,
                'revenue' => $this->addRevenue,
            ]);
            $game->syncRevenueFromItems();

            return true;
        }, attempts: 3);

        if ($created) {
            $this->refreshRoster();
            $this->modal('add-team')->close();
        }
    }

    public function removeParticipation(int $participationId): void
    {
        DB::transaction(function () use ($participationId): void {
            $game = Game::query()->lockForUpdate()->findOrFail($this->game->id);
            if ($game->participations()->whereKey($participationId)->delete()) {
                $game->syncRevenueFromItems();
            }
        }, attempts: 3);

        $this->refreshRoster();
    }

    private function refreshRoster(): void
    {
        $this->game->refresh();
        unset($this->participations, $this->participationPhoneList, $this->teamOptions, $this->revenueItemized);
    }

    public function delete()
    {
        if (! $this->game->removeFromSchedule()) {
            $this->game->refresh();
            unset($this->websitePlayersCount);

            return null;
        }

        return $this->redirect(route('admin.games'), navigate: true);
    }

    /** @param Collection<int, string|null> $phones */
    private function formatPhoneList(Collection $phones): string
    {
        return $phones
            ->filter()
            ->unique()
            ->implode(',');
    }

    private function fillEditForm(): void
    {
        $this->product_id = $this->game->product_id;
        $this->category_id = $this->game->category_id;
        $this->name = $this->game->name;
        $this->played_at = $this->game->played_at->format('Y-m-d\TH:i:s');
        $this->originalPlayedAt = $this->game->played_at->toDateTimeString();
        $this->venue_id = $this->game->venue_id;
        $this->cost = $this->game->cost !== null ? (string) $this->game->cost : '';
    }

    private function fillFinanceForm(): void
    {
        $this->actual_revenue = $this->game->actual_revenue !== null ? (string) $this->game->actual_revenue : '';
        $this->actual_expenses = $this->game->actual_expenses !== null ? (string) $this->game->actual_expenses : '';
    }

    public function render()
    {
        return view('livewire.admin.game-show')
            ->layoutData(['title' => $this->game->name]);
    }
}
