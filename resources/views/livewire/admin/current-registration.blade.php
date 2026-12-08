@use('App\Support\RussianPhone')
@use('Illuminate\Support\Str')

<section class="space-y-4" aria-label="Текущая регистрация">
    @if (! $enabled)
        <div class="space-y-2 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text>Регистрация на сайте выключена</flux:text>
            <flux:link :href="route('admin.games')">Все игры</flux:link>
        </div>
    @else
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <flux:input wire:model.live.debounce.300ms="search" type="search" label="Найти игру или команду"
                icon="magnifying-glass" placeholder=" " clearable class="w-full sm:max-w-sm" />
            <flux:button wire:click="$refresh" icon="arrow-path" class="self-start sm:self-end">
                Обновить список
            </flux:button>
        </div>

        @if ($loadFailed)
            <div role="alert" class="space-y-2 rounded-xl border border-red-300 p-4 dark:border-red-800">
                <flux:text>Не удалось загрузить список регистраций.</flux:text>
                <flux:button wire:click="$refresh" size="sm">Повторить</flux:button>
            </div>
        @elseif ($games->isEmpty())
            <div class="space-y-2 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" role="status">
                @if ($term !== '')
                    <flux:text>По запросу ничего не найдено</flux:text>
                    <flux:button wire:click="clearSearch" size="sm" variant="ghost">Сбросить поиск</flux:button>
                @else
                    <flux:text>Сейчас нет игр с открытой регистрацией</flux:text>
                @endif
            </div>
        @else
            @foreach ($games as $game)
                @php
                    $roster = $rows->get($game->id);
                    $expanded = $roster !== null;
                    $start = $game->localStart()->locale('ru');
                    $websitePlayers = (int) $game->website_players;
                @endphp

                <article wire:key="registration-game-{{ $game->id }}" class="rounded-xl border border-zinc-200 dark:border-zinc-700">
                    <h2>
                        <button type="button" wire:click="toggleGame({{ $game->id }})"
                            aria-expanded="{{ $expanded ? 'true' : 'false' }}"
                            aria-controls="registration-roster-{{ $game->id }}"
                            class="grid w-full min-w-0 cursor-pointer grid-cols-[minmax(0,1fr)_auto] items-start gap-3 rounded-xl p-4 text-left hover:bg-zinc-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-blue-500 dark:hover:bg-zinc-800">
                            <span class="grid min-w-0 gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,0.8fr)]">
                                <span class="min-w-0 space-y-1">
                                    <span class="block wrap-anywhere font-semibold text-zinc-900 dark:text-white">{{ $game->name }}</span>
                                    <span class="block wrap-anywhere text-sm text-zinc-600 dark:text-zinc-300">
                                        {{ $game->product->name }} · {{ $game->category->name }}
                                    </span>
                                    <span class="block wrap-anywhere text-sm text-zinc-600 dark:text-zinc-300">
                                        <time datetime="{{ $start->toIso8601String() }}">{{ Str::ucfirst($start->isoFormat('dd, D MMMM')) }} · {{ $start->format('H:i') }}</time>
                                        · {{ $game->venueName() ?? 'Площадка не указана' }}
                                    </span>
                                </span>

                                <span class="min-w-0 space-y-1 text-sm">
                                    <span class="block">
                                        <span class="font-semibold">Заявок — {{ $game->website_count + $game->ruda_count }}</span>
                                        · Сайт — {{ $game->website_count }} · Руда — {{ $game->ruda_count }}
                                    </span>
                                    <span class="block text-zinc-600 dark:text-zinc-300">
                                        @if ($game->website_count && $game->ruda_count)
                                            <span class="block">Игроков по заявкам сайта — {{ $websitePlayers }}</span>
                                            <span class="block">Заявок Руды с неизвестной численностью — {{ $game->ruda_count }}</span>
                                        @elseif ($game->ruda_count)
                                            Численность игроков неизвестна
                                        @else
                                            Заявлено игроков — {{ $websitePlayers }}
                                        @endif
                                    </span>
                                </span>
                            </span>

                            <flux:icon.chevron-down variant="micro" @class(['mt-1', 'rotate-180' => $expanded]) />
                        </button>
                    </h2>

                    <div id="registration-roster-{{ $game->id }}" @if (! $expanded) hidden @endif>
                        @if ($expanded)
                            <div class="space-y-3 border-t border-zinc-200 p-4 [--registration-columns:minmax(0,1.6fr)_minmax(0,0.65fr)_minmax(0,0.65fr)_minmax(0,1.25fr)_minmax(0,1fr)_minmax(0,1.65fr)] dark:border-zinc-700">
                                @if ($roster->isEmpty())
                                    <flux:text>На эту игру пока никто не зарегистрировался</flux:text>
                                @else
                                    <div aria-hidden="true" class="hidden gap-4 px-2 text-sm font-medium text-zinc-600 xl:grid xl:grid-cols-(--registration-columns) dark:text-zinc-300">
                                        <span>№ и команда</span><span>Источник</span><span>Игроков</span><span>Контакт</span><span>Время</span><span>Комментарий</span>
                                    </div>

                                    <ol class="divide-y divide-zinc-200 dark:divide-zinc-700" role="list">
                                        @foreach ($roster as $row)
                                            <li wire:key="registration-row-{{ $game->id }}-{{ $row['source'] }}-{{ $row['id'] }}"
                                                class="grid grid-cols-2 gap-2 px-2 py-3 text-sm xl:grid-cols-(--registration-columns) xl:gap-4">
                                                <div class="col-span-full min-w-0 wrap-anywhere font-medium xl:col-span-1">
                                                    <span class="mr-1 text-zinc-500">{{ $loop->iteration }}.</span>
                                                    @if ($term !== '' && mb_stripos($row['team'], $term) !== false)
                                                        <mark class="rounded bg-amber-100 px-0.5 text-amber-950 dark:bg-amber-900 dark:text-amber-50">{{ $row['team'] }}</mark>
                                                    @else
                                                        {{ $row['team'] !== '' ? $row['team'] : 'Название не передано' }}
                                                    @endif
                                                </div>
                                                <div><span class="sr-only">Источник: </span>{{ $row['source'] }}</div>
                                                <div><span class="xl:sr-only">Игроков: </span>{{ $row['players'] ?? 'Не указано' }}</div>
                                                <div class="min-w-0 wrap-anywhere">
                                                    <span class="sr-only">Контакт: </span>{{ $row['contact'] ?: '—' }}
                                                    @if ($row['captain'])
                                                        <span class="block text-xs">Капитан: {{ $row['captain'] }}</span>
                                                    @endif
                                                    @if ($row['phone'])
                                                        <span class="block">
                                                            <flux:link href="tel:{{ $row['phone'] }}" class="whitespace-nowrap">{{ RussianPhone::formatted($row['phone']) }}</flux:link>
                                                        </span>
                                                    @endif
                                                </div>
                                                <div class="min-w-0">
                                                    <span class="sr-only">Время: </span>
                                                    @if ($row['time'])
                                                        @php($registered = $row['time']->copy()->setTimezone(config('games.timezone')))
                                                        <time datetime="{{ $registered->toIso8601String() }}">{{ $registered->format('d.m.Y H:i') }}</time>
                                                    @else
                                                        —
                                                    @endif
                                                    @if ($row['source'] === 'Руда')
                                                        <span class="block text-zinc-600 dark:text-zinc-300">Получено CRM</span>
                                                    @endif
                                                </div>
                                                <div class="col-span-full min-w-0 xl:col-span-1">
                                                    <span class="text-zinc-600 xl:sr-only dark:text-zinc-300">Комментарий</span>
                                                    <p class="whitespace-pre-wrap wrap-anywhere">{{ $row['comment'] ?? '—' }}</p>
                                                </div>
                                            </li>
                                        @endforeach
                                    </ol>
                                @endif

                                <flux:link :href="route('admin.games.show', $game)" wire:navigate class="inline-block">
                                    Открыть карточку игры
                                </flux:link>
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach

            {{ $games->links() }}
        @endif
    @endif
</section>
