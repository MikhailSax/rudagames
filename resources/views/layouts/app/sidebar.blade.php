<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('admin.analytics') }}" wire:navigate />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.item icon="home" :href="route('admin.analytics')" :current="request()->routeIs('admin.analytics')" wire:navigate>
                {{ __('Главная') }}
            </flux:sidebar.item>

            @php($pendingTeamRequests = \App\Models\TeamDeletionRequest::query()->pending()->count() + \App\Models\TeamAccessRequest::query()->pending()->where('kind', \App\Models\TeamAccessRequest::CLAIM)->count())
            <flux:sidebar.group
                heading="Игры и команды"
                expandable
                :expanded="request()->routeIs('admin.games', 'admin.games.*', 'admin.teams', 'admin.team-segmentation', 'admin.players', 'admin.products', 'admin.venues')"
            >
                <flux:sidebar.item icon="calendar" :href="route('admin.games')" :current="request()->routeIs('admin.games', 'admin.games.*')" wire:navigate>
                    {{ __('Игры') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="users" :href="route('admin.teams')" :current="request()->routeIs('admin.teams')" :badge="$pendingTeamRequests ?: null" badge-color="amber" wire:navigate>
                    {{ __('Команды') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="adjustments-horizontal" :href="route('admin.team-segmentation')" :current="request()->routeIs('admin.team-segmentation')" wire:navigate>
                    Сегментация команд
                </flux:sidebar.item>
                <flux:sidebar.item icon="user-group" :href="route('admin.players')" :current="request()->routeIs('admin.players')" wire:navigate>
                    {{ __('Игроки') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="squares-2x2" :href="route('admin.products')" :current="request()->routeIs('admin.products')" wire:navigate>
                    {{ __('Продукты') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="map-pin" :href="route('admin.venues')" :current="request()->routeIs('admin.venues')" wire:navigate>
                    {{ __('Площадки') }}
                </flux:sidebar.item>
            </flux:sidebar.group>

            <flux:sidebar.group
                heading="Финансы"
                expandable
                :expanded="request()->routeIs('admin.finance', 'admin.reports', 'admin.incomes', 'admin.expenses')"
            >
                <flux:sidebar.item icon="chart-bar" :href="route('admin.finance')" :current="request()->routeIs('admin.finance')" wire:navigate>
                    {{ __('Финансовая аналитика') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="document-chart-bar" :href="route('admin.reports')" :current="request()->routeIs('admin.reports')" wire:navigate>
                    {{ __('Еженедельные отчёты') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="arrow-trending-up" :href="route('admin.incomes')" :current="request()->routeIs('admin.incomes')" wire:navigate>
                    {{ __('Доходы') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="banknotes" :href="route('admin.expenses')" :current="request()->routeIs('admin.expenses')" wire:navigate>
                    {{ __('Расходы') }}
                </flux:sidebar.item>
            </flux:sidebar.group>

            <flux:sidebar.group
                heading="Связь с клиентами"
                expandable
                :expanded="request()->routeIs('admin.client-chat', 'admin.outreach', 'admin.message-scenarios', 'admin.feedback.*')"
            >
                <flux:sidebar.item icon="chat-bubble-left-right" :href="route('admin.client-chat')" :current="request()->routeIs('admin.client-chat')" wire:navigate>Чат с клиентами</flux:sidebar.item>
                <flux:sidebar.item icon="megaphone" :href="route('admin.outreach')" :current="request()->routeIs('admin.outreach')" wire:navigate>Рассылки</flux:sidebar.item>
                <flux:sidebar.item icon="clock" :href="route('admin.message-scenarios')" :current="request()->routeIs('admin.message-scenarios')" wire:navigate>Автоматические сообщения</flux:sidebar.item>
                <livewire:admin.feedback-indicator :current="request()->routeIs('admin.feedback.*')" />
            </flux:sidebar.group>

            <flux:sidebar.item icon="arrow-up-tray" :href="route('admin.import')" :current="request()->routeIs('admin.import')" wire:navigate>
                {{ __('Обмен данными') }}
            </flux:sidebar.item>

            <flux:spacer />

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
