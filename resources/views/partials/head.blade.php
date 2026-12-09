<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    {{ filled($title ?? null) ? __($title).' — '.config('app.name') : config('app.name') }}
</title>

<link rel="icon" href="data:,">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
