<x-layouts.public-games title="Вход">
    <div class="mx-auto max-w-lg">
        <h1 class="text-4xl font-black tracking-tight">Вход</h1>

        <section class="mt-7 space-y-4 rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
            <h2 class="text-xl font-bold">Участникам</h2>
            <p class="text-sm leading-6 text-slate-600">Войдите, чтобы записать команду на игру и видеть свои заявки.</p>
            <x-public-games.social-login />
        </section>

        <section class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
            <h2 class="text-xl font-bold">Сотрудникам</h2>
            <a href="{{ route('login') }}" class="inline-flex min-h-11 items-center rounded-lg border border-violet-200 px-4 text-sm font-semibold text-violet-800 hover:bg-violet-50 focus-visible:outline-2 focus-visible:outline-violet-700">Войти в панель</a>
        </section>
    </div>
</x-layouts.public-games>
