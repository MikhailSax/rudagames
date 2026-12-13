<?php

use App\Services\ClientCommunications\AfterGameMessages;
use App\Services\ClientCommunications\ClientOutbox;
use App\Services\Outreach\Delivery;
use App\Services\RegistrationNotifications\DeliverRegistrations;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\URL;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('play:preview', function (): int {
    if (! app()->isLocal() || ! in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
        $this->error('Ссылка доступна в локальном приложении с адресом localhost или 127.0.0.1.');

        return 1;
    }

    $this->line(URL::temporarySignedRoute('play.preview', now()->addHour()));

    return 0;
})->purpose('Выдать временную ссылку на вход тестовым капитаном');

// Модуль 3/5: ежедневный пересчёт агрегатов и Marketing Profile команд
Schedule::command('teams:recalculate-profiles')->dailyAt('03:00');

// Модуль 4: ежедневный пересчёт games_count у игроков
Schedule::command('players:recalculate-stats')->dailyAt('03:15');

// Модуль 8: еженедельный отчёт за прошлую неделю (без AI-выводов)
Schedule::command('reports:generate-weekly')->weeklyOn(1, '05:00');

Artisan::command('registrations:deliver', function (DeliverRegistrations $deliveries): void {
    if (config('games.delivery_enabled')) {
        $deliveries->run();
    }
})->purpose('Отправить подтверждения и напоминания о регистрации на игры');

Schedule::command('registrations:deliver')->everyMinute()->withoutOverlapping(3);

Artisan::command('clients:deliver', function (ClientOutbox $outbox, AfterGameMessages $afterGame): void {
    $outbox->run($afterGame);
    app(Delivery::class)->run();
})->purpose('Отправить сообщения клиентам');

Schedule::command('clients:deliver')->everyMinute()->withoutOverlapping(3);
