@use('App\Support\RussianPhone')

<div class="flex min-w-0 max-w-full flex-col gap-6 wrap-anywhere">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <flux:button as="a" href="{{ route('admin.games') }}" wire:navigate variant="ghost" size="sm" icon="arrow-left" class="mb-2">
                К списку игр
            </flux:button>
            <flux:heading size="xl">{{ $game->name }}</flux:heading>
            <div class="mt-1 flex flex-wrap items-center gap-2">
                <flux:badge color="zinc" size="sm">{{ $game->product->name }}</flux:badge>
                <flux:badge color="zinc" size="sm">{{ $game->category->name }}</flux:badge>
                @if ($game->cancelled_at !== null)
                    <flux:badge color="zinc" size="sm">отменена</flux:badge>
                @elseif ($game->isUpcoming())
                    <flux:badge color="blue" size="sm">предстоящая</flux:badge>
                @else
                    <flux:badge color="teal" size="sm">прошедшая</flux:badge>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            @if ($this->websiteRegistrations->whereNull('cancelled_at')->isNotEmpty())
                <flux:button wire:click="openGameNotice">Сообщить участникам</flux:button>
            @endif
            <flux:button variant="ghost" wire:click="openEdit">Изменить</flux:button>
            @if ($game->cancelled_at && $game->isUpcoming())
                <flux:button variant="ghost" wire:click="restoreGame">Восстановить игру</flux:button>
            @elseif (! $game->cancelled_at)
                <flux:button variant="ghost" wire:click="delete"
                    wire:confirm="{{ $this->websiteRegistrations->isNotEmpty() ? 'Отменить игру «'.$game->name.'»?' : 'Удалить игру «'.$game->name.'»? Связанные заявки из Руды будут удалены.' }}">
                    {{ $this->websiteRegistrations->isNotEmpty() ? 'Отменить игру' : 'Удалить' }}
                </flux:button>
            @endif
        </div>
    </div>

    @if ($gameNoticeStatus)
        <flux:text role="status">{{ $gameNoticeStatus }}</flux:text>
    @endif
    <flux:modal name="game-notice" class="w-full max-w-xl">
        <div class="space-y-4">
            <flux:heading size="lg">Сообщение участникам игры</flux:heading>
            <flux:textarea wire:model.live.blur="gameNoticeText" label="Текст сообщения" rows="5" maxlength="2500" />
            <flux:checkbox wire:model.live="includeUnsubscribed" label="Включить получателей без подписки на анонсы" />
            @if ($gameNoticePreview !== null)
                <p>Получателей · {{ count($gameNoticePreview['recipients']) }}. Из них без подписки на анонсы · {{ $gameNoticePreview['unsubscribed'] }}.</p>
                @if ($gameNoticePreview['unavailable'] !== [])
                    <details>
                        <summary class="cursor-pointer">Кому сообщение не уйдёт · {{ count($gameNoticePreview['unavailable']) }}</summary>
                        <ul class="mt-2 max-h-40 list-disc overflow-y-auto pl-5 text-sm">
                            @foreach ($gameNoticePreview['unavailable'] as $reason)
                                <li>{{ $reason }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
                @if ($gameNoticePreview['recipients'] !== [])
                    <flux:button variant="primary" wire:click="sendGameNotice" wire:loading.attr="disabled">Подтвердить отправку</flux:button>
                @endif
            @else
                <flux:button wire:click="previewGameNotice" wire:loading.attr="disabled">Проверить получателей</flux:button>
            @endif
        </div>
    </flux:modal>

    @if ($reviewPlayedAt !== null)
        <div x-init="$wire.openDateReview()">
            <flux:error name="date_review" />
        </div>
    @endif

    @if ($game->cancelled_at)
        <flux:text>{{ $game->cancellation_reason === 'ruda' ? 'Игра отменена после удаления из расписания Руды.' : 'Игра отменена организатором.' }}</flux:text>
    @endif

    <div class="grid grid-cols-1 gap-4 min-[400px]:grid-cols-2 lg:grid-cols-4">
        <flux:card class="space-y-1">
            <flux:text size="sm" variant="subtle">Дата и время</flux:text>
            <flux:heading size="lg">{{ $game->played_at->format('d.m.Y H:i') }}</flux:heading>
        </flux:card>
        <flux:card class="space-y-1">
            <flux:text size="sm" variant="subtle">Площадка</flux:text>
            <flux:heading size="lg">{{ $game->venueName() ?? 'Площадка уточняется' }}</flux:heading>
            @if ($game->venueRecord?->address)
                <flux:text size="sm">{{ $game->venueRecord->address }}</flux:text>
            @endif
        </flux:card>
        <flux:card class="space-y-1">
            <flux:text size="sm" variant="subtle">Стоимость участия</flux:text>
            <flux:heading size="lg">{{ $game->cost !== null ? number_format($game->cost, 0, ',', ' ').' ₽' : '—' }}</flux:heading>
        </flux:card>
        <flux:card class="space-y-1">
            <flux:text size="sm" variant="subtle">Команд участвовало</flux:text>
            <flux:heading size="lg">{{ $this->participations->count() }}</flux:heading>
        </flux:card>
    </div>

    <flux:card class="space-y-4">
        <div class="flex items-center justify-between">
            <flux:heading size="md">Финансы</flux:heading>
            <flux:button size="sm" variant="ghost" wire:click="openFinance">
                {{ $game->actual_revenue !== null ? 'Изменить' : 'Внести финансы' }}
            </flux:button>
        </div>

            <div class="grid grid-cols-2 gap-4 lg:grid-cols-5">
                <div>
                    <flux:text size="sm" variant="subtle">Выручка</flux:text>
                    <flux:heading size="lg">{{ $game->actual_revenue !== null ? number_format($game->actual_revenue, 0, ',', ' ').' ₽' : 'Не внесено' }}</flux:heading>
                    @if ($game->hasUnverifiedRevenue())
                        <flux:text size="sm">Источник выручки не подтверждён</flux:text>
                    @endif
                </div>
                <div>
                    <flux:text size="sm" variant="subtle">Расходы</flux:text>
                    <flux:heading size="lg">{{ $game->actual_expenses !== null ? number_format($game->actual_expenses, 0, ',', ' ').' ₽' : 'Не внесено' }}</flux:heading>
                </div>
                <div>
                    <flux:text size="sm" variant="subtle">Прибыль</flux:text>
                    <flux:heading size="lg" class="text-green-600 dark:text-green-400">{{ $game->profit !== null ? number_format($game->profit, 0, ',', ' ').' ₽' : '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text size="sm" variant="subtle">Средний чек</flux:text>
                    <flux:heading size="lg">{{ $this->avgCheck !== null ? number_format($this->avgCheck, 0, ',', ' ').' ₽' : '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text size="sm" variant="subtle">Средний размер команды</flux:text>
                    <flux:heading size="lg">{{ $this->avgTeamSize ?? '—' }}</flux:heading>
                </div>
            </div>

        <div class="border-t border-zinc-100 dark:border-zinc-800 pt-3 space-y-2">
            <div class="flex items-center justify-between gap-2">
                <flux:text size="sm" variant="subtle">Доходы сверх билетов</flux:text>
                <flux:button size="sm" variant="ghost" icon="plus" :href="route('admin.incomes', ['game' => $game->id])" wire:navigate>
                    Добавить доход
                </flux:button>
            </div>
            @forelse ($this->gameIncomes as $income)
                <div class="flex items-center justify-between gap-2" wire:key="game-income-{{ $income->id }}">
                    <flux:text>{{ $income->category->name }}{{ $income->comment ? ' · '.$income->comment : '' }}</flux:text>
                    <flux:text>{{ number_format($income->amount, 0, ',', ' ') }} ₽</flux:text>
                </div>
            @empty
                <flux:text size="sm" variant="subtle">Нет. Билеты из Руды учитываются в выручке сами.</flux:text>
            @endforelse
        </div>

        <div class="border-t border-zinc-100 dark:border-zinc-800 pt-3 space-y-2">
            <div class="flex items-center justify-between gap-2">
                <flux:text size="sm" variant="subtle">Расходы по статьям</flux:text>
                <flux:button size="sm" variant="ghost" icon="plus" wire:click="openExpense">
                    Добавить расход
                </flux:button>
            </div>
            @forelse ($this->gameExpenses as $expense)
                <div class="flex items-center justify-between gap-2" wire:key="game-expense-{{ $expense->id }}">
                    <flux:text>{{ $expense->category->name }}{{ $expense->comment ? ' · '.$expense->comment : '' }}</flux:text>
                    <flux:text>{{ number_format($expense->amount, 0, ',', ' ') }} ₽</flux:text>
                </div>
            @empty
                <flux:text size="sm" variant="subtle">Пока нет. Если добавить, сумма расходов игры будет считаться по ним автоматически.</flux:text>
            @endforelse
        </div>
    </flux:card>

    <flux:card class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:heading size="md">Команды, участвовавшие в игре</flux:heading>
            <flux:button size="sm" variant="ghost" icon="plus" wire:click="openAddTeam">
                Добавить команду
            </flux:button>
        </div>

        <flux:table container:class="min-w-0 max-w-full [&>ui-table-scroll-area]:relative [&>ui-table-scroll-area]:block">
            <flux:table.columns>
                <flux:table.column>Команда</flux:table.column>
                <flux:table.column>Капитан</flux:table.column>
                <flux:table.column>Телефон</flux:table.column>
                <flux:table.column>Название на момент игры</flux:table.column>
                <flux:table.column>Игроков</flux:table.column>
                <flux:table.column>Выручка</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->participations as $participation)
                    <flux:table.row wire:key="participation-{{ $participation->id }}">
                        <flux:table.cell>
                            <div class="font-medium">{{ $participation->team?->current_name ?? '— команда удалена —' }}</div>
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:text size="sm" variant="subtle">{{ $participation->team?->captain_name ?? '—' }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell>
                            @php($phone = RussianPhone::international($participation->team?->phone))
                            @if ($phone !== null)
                                <div class="flex items-center gap-2" x-data="{ copied: false }">
                                    <span>{{ $phone }}</span>
                                    <button
                                        type="button"
                                        title="Скопировать номер"
                                        x-on:click="navigator.clipboard.writeText(@js($phone)); copied = true; setTimeout(() => copied = false, 1500)"
                                        class="text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-200"
                                    >
                                        <flux:icon x-show="!copied" name="clipboard" class="w-4 h-4" />
                                        <flux:icon x-show="copied" x-cloak name="check" class="w-4 h-4 text-green-600" />
                                    </button>
                                </div>
                            @else
                                —
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <flux:text size="sm" variant="subtle">{{ $participation->team_name_at_time }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell>{{ $participation->players_count }}</flux:table.cell>
                        <flux:table.cell>{{ number_format($participation->revenue, 0, ',', ' ') }} ₽</flux:table.cell>
                        <flux:table.cell>
                            <flux:button
                                size="xs"
                                variant="ghost"
                                icon="trash"
                                wire:click="removeParticipation({{ $participation->id }})"
                                wire:confirm="Убрать команду «{{ $participation->team_name_at_time }}» из игры?"
                            />
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="7">
                            <flux:text variant="subtle">Для этой игры пока нет итогов.</flux:text>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        @include('livewire.admin.partials.copy-game-phones', ['phones' => $this->participationPhoneList])
    </flux:card>

    @include('livewire.admin.partials.website-registrations')
    @include('livewire.admin.partials.feedback-readiness')
    @if (! $game->isUpcoming() && $game->cancelled_at === null)
        @include('livewire.admin.partials.attendance-messages')
    @endif

    @if ($this->registrations->isNotEmpty())
        <flux:card class="space-y-4">
            <div>
                <flux:heading size="md">Заявки из Руды ({{ $this->registrations->count() }})</flux:heading>
                <flux:text size="sm" variant="subtle">Команды, записавшиеся на игру. В участники они попадут после того, как ведущий внесёт итоги в Руде.</flux:text>
            </div>

            <flux:table container:class="min-w-0 max-w-full [&>ui-table-scroll-area]:relative [&>ui-table-scroll-area]:block">
                <flux:table.columns>
                    <flux:table.column>Команда</flux:table.column>
                    <flux:table.column>Контакт при записи</flux:table.column>
                    <flux:table.column>Телефон</flux:table.column>
                    <flux:table.column>Email</flux:table.column>
                    <flux:table.column>Текущий капитан команды</flux:table.column>
                    <flux:table.column>В базе CRM</flux:table.column>
                    <flux:table.column>Заявка</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->registrations as $registration)
                        <flux:table.row wire:key="registration-{{ $registration->id }}">
                            <flux:table.cell>
                                <div class="font-medium">{{ $registration->team_name ?? '—' }}</div>
                            </flux:table.cell>
                            <flux:table.cell>{{ $registration->registrant_name ?: ($registration->captain_name ?: 'Не указан') }}</flux:table.cell>
                            <flux:table.cell>{{ $registration->registrant_phone ?: ($registration->captain_phone ?: 'Не указан') }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:text size="sm" variant="subtle">{{ $registration->registrant_email ?: ($registration->captain_email ?: 'Не указан') }}</flux:text>
                            </flux:table.cell>
                            <flux:table.cell>
                                @include('livewire.admin.partials.registration-current-captain', ['team' => $registration->team])
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($registration->team)
                                    <flux:link :href="route('admin.teams', ['team' => $registration->team_id])" wire:navigate>{{ $registration->team->current_name }}</flux:link>
                                @else
                                    <flux:badge size="sm" color="zinc">новая</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:text size="sm" variant="subtle">{{ $registration->created_at->format('d.m.Y H:i') }}</flux:text>
                                @if ($registration->cancelled_at !== null)
                                    <flux:badge size="sm" color="zinc">Отменена в CRM</flux:badge>
                                @endif
                                @if ($this->game->isOpenForRegistration())
                                    <flux:button size="xs" variant="ghost"
                                        wire:click="setRudaRegistrationCancelled({{ $registration->id }}, {{ $registration->cancelled_at === null ? 'true' : 'false' }})">
                                        {{ $registration->cancelled_at === null ? 'Отметить отмену в CRM' : 'Восстановить в CRM' }}
                                    </flux:button>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>

            @include('livewire.admin.partials.copy-game-phones', ['phones' => $this->registrationPhoneList])
        </flux:card>
    @endif

    <flux:modal name="edit-game" class="max-w-2xl">
        <div class="space-y-6">
            <flux:heading size="lg">Редактировать игру</flux:heading>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <flux:select wire:model.live="product_id" label="Продукт" placeholder="Выберите продукт">
                    <flux:select.option value="">Выберите продукт</flux:select.option>
                    @foreach ($this->products as $product)
                        <flux:select.option value="{{ $product->id }}">{{ $product->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="category_id" label="Категория" placeholder="Выберите категорию">
                    <flux:select.option value="">Выберите категорию</flux:select.option>
                    @foreach ($this->categoriesForSelectedProduct as $category)
                        <flux:select.option value="{{ $category->id }}">{{ $category->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="name" label="Название игры" class="sm:col-span-2" />

                <flux:input wire:model="played_at" label="Дата и время" type="datetime-local" step="1" />
                @include('livewire.admin.partials.venue-select', ['venueRequired' => false, 'venueFallback' => $game->venueName()])

                <flux:input wire:model="cost" label="Стоимость участия, ₽" type="number" step="0.01" />
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">Отмена</flux:button>
                </flux:modal.close>
                <flux:button wire:click="saveEdit" variant="primary">Сохранить</flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="add-team" class="max-w-lg">
        <div class="space-y-5">
            <flux:heading size="lg">Добавить команду в игру</flux:heading>

            <flux:input wire:model.live.debounce.300ms="teamSearch" icon="magnifying-glass" placeholder="Название, капитан или телефон" />

            <div class="max-h-64 overflow-y-auto border border-zinc-200 dark:border-zinc-700 rounded-md divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->teamOptions as $team)
                    <button
                        type="button"
                        wire:key="team-option-{{ $team->id }}"
                        wire:click="selectTeam({{ $team->id }})"
                        class="w-full text-left px-3 py-2 flex items-center justify-between gap-2 hover:bg-zinc-50 dark:hover:bg-zinc-800 {{ $addTeamId === $team->id ? 'bg-blue-50 dark:bg-blue-500/10' : '' }}"
                    >
                        <div class="min-w-0">
                            <div class="font-medium truncate">{{ $team->current_name }}</div>
                            <flux:text size="sm" variant="subtle">{{ $team->captain_name ?? '—' }} · {{ $team->phone ?? 'без телефона' }}</flux:text>
                        </div>
                        @if ($addTeamId === $team->id)
                            <flux:icon name="check" class="w-4 h-4 text-blue-600 shrink-0" />
                        @endif
                    </button>
                @empty
                    <div class="px-3 py-4">
                        <flux:text size="sm" variant="subtle">Ничего не найдено. Новую команду можно создать в разделе «Команды».</flux:text>
                    </div>
                @endforelse
            </div>
            @error('addTeamId')
                <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text>
            @enderror

            <div class="grid grid-cols-2 gap-4">
                <flux:input wire:model.live.debounce.300ms="addPlayersCount" type="number" min="0" label="Игроков" />
                <flux:input wire:model="addRevenue" type="number" step="0.01" min="0" label="Выручка, ₽" />
            </div>
            @if ($game->cost !== null)
                <flux:text size="sm" variant="subtle">Выручка подставится как игроки × {{ number_format($game->cost, 0, ',', ' ') }} ₽, её можно поправить.</flux:text>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">Отмена</flux:button>
                </flux:modal.close>
                <flux:button wire:click="addTeam" variant="primary">Добавить</flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="game-expense-form" class="max-w-md">
        <form wire:submit="saveExpense" class="space-y-4">
            <flux:heading size="lg">Новый расход</flux:heading>

            @if ($this->gameExpenseCategories->isEmpty())
                <flux:callout variant="warning" icon="exclamation-triangle">
                    <flux:callout.text>Сначала добавьте подкатегорию расходов по играм в разделе «Расходы».</flux:callout.text>
                </flux:callout>
            @else
                <flux:select wire:model="expenseCategoryId" label="Подкатегория" placeholder="Выберите подкатегорию" required>
                    <flux:select.option value="">Выберите подкатегорию</flux:select.option>
                    @foreach ($this->gameExpenseCategories as $category)
                        <flux:select.option :value="$category->id">{{ $category->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="expenseAmount" label="Сумма, ₽" type="number" step="0.01" min="0.01" required />
                <flux:input wire:model="expenseComment" label="Комментарий" placeholder="Необязательно" maxlength="255" />
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">Отмена</flux:button>
                </flux:modal.close>
                @if ($this->gameExpenseCategories->isNotEmpty())
                    <flux:button type="submit" variant="primary">Сохранить</flux:button>
                @endif
            </div>
        </form>
    </flux:modal>

    <flux:modal name="finance-form" class="max-w-md">
        <div class="space-y-6">
            <flux:heading size="lg">Финансы игры</flux:heading>
            <flux:text size="sm" variant="subtle">
                Вносится после проведения игры — на основе этих данных считается прибыль.
            </flux:text>

            @if ($this->revenueItemized)
                <flux:text size="sm" variant="subtle">
                    Выручка считается сама: билеты из Руды и доходы по игре, {{ number_format((float) $game->actual_revenue, 0, ',', ' ') }} ₽. Доп. доходы вносятся на странице «Доходы».
                </flux:text>
            @else
                <flux:input wire:model="actual_revenue" label="Фактическая выручка, ₽" type="number" step="0.01" />
            @endif
            @if ($this->gameExpenses->isNotEmpty())
                <flux:text size="sm" variant="subtle">
                    Расходы считаются по статьям: {{ number_format($this->gameExpenses->sum('amount'), 0, ',', ' ') }} ₽. Изменить их можно на странице «Расходы».
                </flux:text>
            @else
                <flux:input wire:model="actual_expenses" label="Расходы, ₽" type="number" step="0.01" />
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="filled">Отмена</flux:button>
                </flux:modal.close>
                <flux:button wire:click="saveFinance" variant="primary">Сохранить</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
