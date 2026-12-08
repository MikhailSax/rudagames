@props([
    'sidebar' => false,
])

<a {{ $attributes->class([
    'inline-flex min-h-10 min-w-0 items-center rounded-md text-sm font-semibold text-zinc-900 dark:text-zinc-100',
    'px-2' => $sidebar,
    'me-4' => ! $sidebar,
]) }}>
    {{ config('app.name') }}
</a>
