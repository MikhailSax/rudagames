<?php

// Run from the staging app directory under the existing stage-telegram-poll.lock cron lock.
use App\Http\Controllers\TelegramWebhookController;
use App\Services\ParticipantAuth\Provider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('staging') || rtrim(config('app.url'), '/') !== 'https://quizuu.ru/rudagames-stage-4cb14e5d813c'
    || config('database.default') !== 'sqlite' || realpath(config('database.connections.sqlite.database')) !== getcwd().'/database/stage.sqlite') {
    exit(8);
}

$token = (string) config('services.telegram.bot_token');
$secret = (string) config('services.telegram.webhook_secret');
if ($secret === '' || ! Provider::Telegram->clientId() || ! str_starts_with($token, Provider::Telegram->clientId().':')) {
    exit(11);
}

$cursor = storage_path('framework/stage-telegram.offset');
$offset = is_file($cursor) ? (int) file_get_contents($cursor) : 0;
$deadline = time() - (int) date('s') + 59;
$processed = 0;

try {
    while (($remaining = $deadline - time()) >= 3) {
        $wait = min(20, $remaining - 2);
        $response = Http::connectTimeout(2)->timeout($wait + 2)->post("https://api.telegram.org/bot{$token}/getUpdates", [
            'offset' => $offset, 'limit' => 30, 'timeout' => $wait, 'allowed_updates' => ['message', 'my_chat_member'],
        ]);
        $updates = $response->json('result');
        if (! $response->ok() || $response->json('ok') !== true || ! is_array($updates)) {
            printf("TG polling HTTP %d\n", $response->status());
            exit(12);
        }

        foreach ($updates as $update) {
            $id = $update['update_id'] ?? null;
            if (! is_int($id) || $id < $offset) {
                continue;
            }

            $request = Request::create('/telegram/webhook', 'POST', $update, [], [], ['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $secret]);
            $result = $app->call($app->make(TelegramWebhookController::class), ['request' => $request]);
            if ($result->getStatusCode() !== 204) {
                exit(13);
            }
            $offset = $id + 1;
            if (file_put_contents($cursor.'.next', (string) $offset) === false || ! rename($cursor.'.next', $cursor)) {
                exit(14);
            }
            $processed++;
        }
    }
    printf("TG long poll processed=%d\n", $processed);
} catch (Throwable $e) {
    printf("TG polling exception=%s\n", $e::class);
    exit(15);
}
