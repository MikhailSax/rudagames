<?php

use App\Livewire\Admin\BulkOutreach;
use App\Models\ClientMessage;
use App\Models\OutreachItem;
use App\Models\Participant;
use App\Models\Team;
use App\Models\User;
use App\Services\Messenger\TelegramMessengerSender;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

// --- Team model helpers ---

test('telegramLinkToken generates and persists a token once', function () {
    $team = Team::create(['phone' => '79001110001', 'current_name' => 'Команда А']);

    $token = $team->telegramLinkToken();

    expect($token)->not->toBeEmpty();
    expect($team->fresh()->telegram_link_token)->toBe($token);

    // Calling again returns the SAME token, doesn't regenerate.
    expect($team->telegramLinkToken())->toBe($token);
});

test('telegramInviteUrl is null without a configured bot username', function () {
    config(['services.telegram.bot_username' => null]);
    $team = Team::create(['phone' => '79001110002', 'current_name' => 'Команда Б']);

    expect($team->telegramInviteUrl())->toBeNull();
});

test('telegramInviteUrl builds a valid t.me deep link when bot username is configured', function () {
    config(['services.telegram.bot_username' => 'RudaGamesBot']);
    $team = Team::create(['phone' => '79001110003', 'current_name' => 'Команда В']);

    $url = $team->telegramInviteUrl();

    expect($url)->toStartWith('https://t.me/RudaGamesBot?start=');
    expect($url)->toContain($team->fresh()->telegram_link_token);
});

test('isTelegramLinked reflects whether a chat_id is set', function () {
    $team = Team::create(['phone' => '79001110004', 'current_name' => 'Команда Г']);
    expect($team->isTelegramLinked())->toBeFalse();

    $team->update(['telegram_chat_id' => '555']);
    expect($team->fresh()->isTelegramLinked())->toBeTrue();
});

// --- Webhook: linking a team via /start <token> ---

test('webhook links a team when given a valid start token', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    config(['services.telegram.bot_token' => 'test-token', 'services.telegram.webhook_secret' => null]);

    $team = Team::create(['phone' => '79001110005', 'current_name' => 'Команда Д']);
    $token = $team->telegramLinkToken();

    $response = $this->postJson(route('telegram.webhook'), [
        'message' => [
            'chat' => ['id' => 987654],
            'text' => "/start {$token}",
        ],
    ]);

    $response->assertNoContent();

    $team->refresh();
    expect($team->telegram_chat_id)->toBe('987654');
    expect($team->telegram_linked_at)->not->toBeNull();
});

test('webhook ignores an unknown or expired start token without crashing', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    config(['services.telegram.bot_token' => 'test-token']);

    $response = $this->postJson(route('telegram.webhook'), [
        'message' => [
            'chat' => ['id' => 111],
            'text' => '/start does-not-exist',
        ],
    ]);

    $response->assertNoContent();
    expect(Team::where('telegram_chat_id', '111')->exists())->toBeFalse();
});

test('webhook handles a bare /start with no token gracefully', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    config(['services.telegram.bot_token' => 'test-token']);

    $response = $this->postJson(route('telegram.webhook'), [
        'message' => [
            'chat' => ['id' => 222],
            'text' => '/start',
        ],
    ]);

    $response->assertNoContent();
});

test('webhook rejects requests with a wrong secret token when a secret is configured', function () {
    config(['services.telegram.webhook_secret' => 'expected-secret']);

    $response = $this->postJson(
        route('telegram.webhook'),
        ['message' => ['chat' => ['id' => 1], 'text' => '/start x']],
        ['X-Telegram-Bot-Api-Secret-Token' => 'wrong-secret']
    );

    $response->assertForbidden();
});

// --- TelegramMessengerSender ---

test('TelegramMessengerSender does not send without a bot token', function () {
    $sender = new TelegramMessengerSender(null);

    expect($sender->send('79001110006', 'привет'))->toBeFalse();
});

test('TelegramMessengerSender does not send to a team that has not linked Telegram', function () {
    Team::create(['phone' => '79001110007', 'current_name' => 'Команда Е']);
    $sender = new TelegramMessengerSender('test-token');

    expect($sender->send('79001110007', 'привет'))->toBeFalse();
});

test('TelegramMessengerSender sends successfully to a linked team', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    Team::create([
        'phone' => '79001110008',
        'current_name' => 'Команда Ж',
        'telegram_chat_id' => '424242',
    ]);

    $sender = new TelegramMessengerSender('test-token');

    expect($sender->send('79001110008', 'привет'))->toBeTrue();

    Http::assertSent(function ($request) {
        return $request->url() === 'https://api.telegram.org/bottest-token/sendMessage'
            && $request['chat_id'] === '424242'
            && $request['text'] === 'привет';
    });
});

test('TelegramMessengerSender returns false when Telegram responds with an error', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 400)]);
    Team::create([
        'phone' => '79001110009',
        'current_name' => 'Команда З',
        'telegram_chat_id' => '999',
    ]);

    $sender = new TelegramMessengerSender('test-token');

    expect($sender->send('79001110009', 'привет'))->toBeFalse();
});

// --- BulkOutreach messenger channel ---

test('a bulk campaign keeps the selected teams across pages and sends separately to a shared captain', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    config([
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
    ]);
    $participant = Participant::create(['provider' => 'telegram', 'provider_subject' => 'bulk', 'messenger_id' => '111222']);
    $participant->forceFill(['notification_status' => Participant::ENABLED, 'marketing_consent_at' => now(), 'chat_allowed_at' => now()])->save();
    $participant->teams()->create(['current_name' => 'Альфа']);
    $participant->teams()->create(['current_name' => 'Ястреб']);
    $excluded = $participant->teams()->create(['current_name' => 'Эхо']);
    $serviceOnly = Participant::create(['provider' => 'telegram', 'provider_subject' => 'no-marketing', 'messenger_id' => '999']);
    confirmRegistrationChat($serviceOnly);
    $serviceOnly->teams()->create(['current_name' => 'Бета']);
    foreach (range(1, 24) as $index) {
        Team::create(['current_name' => 'Запасная команда '.$index]);
    }

    Livewire::actingAs(User::factory()->create())->test(BulkOutreach::class)->call('createCampaign')
        ->assertSee('Клиент не подписан на рассылку')
        ->call('selectAll')->call('setPage', 2)->call('toggle', $excluded->id)
        ->set('channel', 'telegram')->set('versions.common.0.doc.content.0.content', [['type' => 'text', 'text' => 'Привет, {team}!']])
        ->call('go', 3)->call('review')->call('confirmCampaign')->call('confirmCampaign')
        ->assertHasNoErrors()->assertSet('step', 4);

    $this->artisan('clients:deliver')->assertSuccessful();
    $this->artisan('clients:deliver')->assertSuccessful();
    expect(ClientMessage::where('status', 'sent')->pluck('body')->sort()->values()->all())->toBe(['Привет, Альфа!', 'Привет, Ястреб!']);
    Http::assertSentCount(2);
});

test('outreach copies unique phones from selected teams across pages independently of the messenger channel', function () {
    config([
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
        'services.participant_notifications.vk.group_id' => '123',
        'services.participant_notifications.vk.group_token' => 'example',
    ]);
    $telegram = Participant::create([
        'provider' => 'telegram', 'provider_subject' => 'copy-telegram', 'messenger_id' => '111', 'phone' => '79001110009',
    ]);
    $vk = Participant::create([
        'provider' => 'vk', 'provider_subject' => 'copy-vk', 'messenger_id' => '222', 'phone' => '79001110002',
    ]);
    foreach ([$telegram, $vk] as $captain) {
        $captain->forceFill(['notification_status' => Participant::ENABLED, 'marketing_consent_at' => now(), 'chat_allowed_at' => now()])->save();
    }

    $segment = ['lifecycle_stage' => 'ядро сообщества'];
    $phoneOnly = Team::create($segment + ['current_name' => 'A', 'phone' => '8 (900) 111-00-01']);
    $telegram->teams()->create($segment + ['current_name' => 'B', 'phone' => '79001110001']);
    $smsCaptain = Participant::create([
        'provider' => 'telegram', 'provider_subject' => 'copy-phone-only', 'phone' => '79001110001',
    ]);
    foreach (range(1, 23) as $index) {
        Team::create($segment + ['current_name' => 'C '.$index]);
    }
    $vkTeam = $vk->teams()->create($segment + ['current_name' => 'D']);
    $excluded = Team::create($segment + ['current_name' => 'Z', 'phone' => '79001110003']);
    foreach (range(1, 520) as $index) {
        $smsCaptain->teams()->create($segment + ['current_name' => 'ZZ '.$index]);
    }
    Team::create(['current_name' => 'Вне сегмента', 'phone' => '79001110004']);

    Livewire::actingAs(User::factory()->create())->test(BulkOutreach::class)->call('createCampaign')
        ->set('lifecycleFilter', 'ядро сообщества')
        ->assertSee('Скопировать все номера')->assertSeeHtml('></textarea>')
        ->assertSee('+79001110001')->assertDontSee('+79001110009')
        ->call('toggle', $phoneOnly->id)->assertSeeHtml('>+79001110001</textarea>')
        ->call('toggle', $phoneOnly->id)->assertSeeHtml('></textarea>')
        ->call('selectAll')->call('setPage', 2)
        ->assertSeeHtml('>+79001110001,+79001110002,+79001110003</textarea>')
        ->call('toggle', $excluded->id)->set('channel', 'telegram')
        ->assertSeeHtml('>+79001110001,+79001110002</textarea>')->assertSee('У капитана другой мессенджер')
        ->set('channel', 'vk')->assertSeeHtml('>+79001110001,+79001110002</textarea>')
        ->set('versions.common.0.doc.content.0.content', [['type' => 'text', 'text' => 'Привет, {team}!']])
        ->call('go', 3)->call('review')->call('confirmCampaign')
        ->assertHasNoErrors()->assertSet('step', 4);

    expect(OutreachItem::query()->pluck('team_id')->all())->toBe([$vkTeam->id]);
});
