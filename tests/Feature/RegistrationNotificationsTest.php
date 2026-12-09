<?php

use App\Http\Controllers\PublicGameController;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\RegistrationDelivery;
use App\Models\Venue;
use App\Services\ClientCommunications\ClientInbox;
use App\Services\ParticipantAuth\Provider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set([
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
        'services.participant_notifications.vk.group_id' => '100',
        'services.participant_notifications.vk.group_token' => 'example',
        'services.participant_notifications.vk.callback_secret' => 'vk-callback-example',
        'services.participant_notifications.vk.callback_confirmation' => 'confirmation-example',
    ]);
    Http::preventStrayRequests();
});

it('returns from onboarding to every account tab and saves the separate announcements choice', function (string $section, bool $allow) {
    $player = Participant::create(['provider' => 'telegram', 'provider_subject' => 'ready-account', 'messenger_id' => '501']);
    $player->forceFill(['chat_allowed_at' => now()])->save();
    $target = route('play.account', ['section' => $section]);
    $this->actingAs($player, 'participant')->get($target)->assertOk()->assertDontSeeText('Получать сообщения об играх?');
    $this->post(route('play.notifications.onboarding'), ['decision' => $allow ? 'allow' : 'decline', 'section' => $section, 'marketing' => false])
        ->assertRedirect($target);
    expect($player->fresh()->notification_status)->toBe($allow ? Participant::ENABLED : Participant::DISABLED)
        ->and($player->fresh()->marketing_consent_at)->toBeNull();
    $this->actingAs($player->fresh(), 'participant')->get($target)->assertOk()->assertDontSeeText('Получать сообщения об играх?');
})->with(array_keys(PublicGameController::ACCOUNT_SECTIONS))->with([true, false]);

it('falls back to the games tab for an unknown onboarding section', function () {
    $player = Participant::create(['provider' => 'vk', 'provider_subject' => '509']);
    $this->actingAs($player, 'participant')->post(route('play.notifications.onboarding'), ['decision' => 'decline', 'section' => 'https://example.test'])
        ->assertRedirect(route('play.account', ['section' => 'games']));
    expect($player->fresh()->notification_status)->toBe(Participant::DISABLED);
});

it('links the VK widget once and only to the VK account that signed in', function () {
    $participant = Participant::create(['provider' => 'vk', 'provider_subject' => '503']);
    $widget = route('play.notifications.vk');
    $this->postJson($widget)->assertForbidden();
    $this->actingAs($participant, 'participant')->get(route('play.account'))
        ->assertSeeText('Разрешите ВКонтакте присылать подтверждения и напоминания об играх.');
    $key = $this->postJson($widget)->assertOk()->assertJson(['group' => '100', 'connected' => false])->json('key');
    $payload = ['group_id' => 100, 'secret' => 'vk-callback-example', 'type' => 'message_allow'];
    $this->postJson(route('play.vk.webhook'), $payload + ['object' => ['user_id' => 504, 'key' => $key]])->assertOk();
    $this->getJson($widget)->assertJson(['connected' => false]);
    $grant = $payload + ['object' => ['user_id' => 503, 'key' => $key]];
    $this->postJson(route('play.vk.webhook'), $grant)->assertOk();
    $this->getJson($widget)->assertJson(['connected' => true]);
    $payload['type'] = 'message_deny';
    $this->postJson(route('play.vk.webhook'), $payload + ['object' => ['user_id' => 503]])->assertOk();
    $this->postJson(route('play.vk.webhook'), $grant)->assertOk();
    $this->getJson($widget)->assertJson(['connected' => false]);

    expect(Participant::count())->toBe(1);
});

it('uses Telegram website permission received before login to send exactly one welcome', function () {
    config(['app.url' => 'https://play.example.test', 'services.telegram.webhook_secret' => 'telegram-secret']);
    Http::fake(['api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $this->postJson(route('telegram.webhook'), ['message' => [
        'chat' => ['id' => 456, 'type' => 'private'], 'from' => ['id' => 456], 'connected_website' => 'play.example.test',
    ]], ['X-Telegram-Bot-Api-Secret-Token' => 'telegram-secret'])->assertNoContent();
    $inbox = app(ClientInbox::class);
    $identity = ['provider_subject' => 'telegram-login', 'messenger_id' => '456', 'name' => 'Игрок'];
    $participant = $inbox->login(Provider::Telegram, $identity);
    expect($participant->notification_status)->toBe(Participant::ENABLED)
        ->and($participant->marketing_consent_at)->toBeNull();
    $inbox->login(Provider::Telegram, $identity);
    $this->artisan('clients:deliver')->assertSuccessful();
    $this->artisan('clients:deliver')->assertSuccessful();
    Http::assertSentCount(1);
    expect($participant->clientMessages()->where('kind', 'welcome')->sole()->status)->toBe('sent');
});

it('keeps a refusal even if the chat later opens', function () {
    $captain = Participant::create(['provider' => 'vk', 'provider_subject' => '404']);
    $prompt = route('play.notifications.onboarding');
    $cabinet = route('play.account', ['section' => 'teams']);
    $this->get(route('home'))->assertDontSeeText('Получать сообщения об играх?');
    $this->post($prompt, ['decision' => 'allow'])->assertRedirect(route('play.login'));
    $this->actingAs($captain, 'participant')->get($cabinet)
        ->assertOk()->assertDontSeeText('Получать сообщения об играх?');
    $this->post($prompt, ['decision' => 'decline', 'marketing' => '1', 'section' => 'teams'])->assertRedirect($cabinet);
    $this->postJson(route('play.vk.webhook'), [
        'type' => 'message_allow', 'group_id' => 100, 'secret' => 'vk-callback-example', 'object' => ['user_id' => 404],
    ])->assertOk();
    $this->post($prompt, ['decision' => 'allow', 'marketing' => '1', 'section' => 'teams'])->assertRedirect($cabinet);

    $captain->refresh();
    expect($captain->notification_status)->toBe(Participant::DISABLED)
        ->and($captain->marketing_consent_at)->toBeNull()->and($captain->chat_allowed_at)->not->toBeNull();
    $this->actingAs($captain, 'participant')->get($cabinet)->assertDontSeeText('Получать сообщения об играх?');
});

it('enables service messages for an existing chat and saves announcements only when checked', function (bool $marketing) {
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'ready-chat', 'messenger_id' => '123']);
    $captain->forceFill(['chat_allowed_at' => now()])->save();
    $this->actingAs($captain, 'participant')->post(route('play.notifications.onboarding'), [
        'decision' => 'allow', 'marketing' => $marketing,
    ])->assertRedirect(route('play.account', ['section' => 'games']));
    $captain->refresh();
    expect($captain->notification_status)->toBe(Participant::ENABLED)
        ->and($captain->marketing_consent_at !== null)->toBe($marketing);
    $this->actingAs($captain, 'participant')->get(route('play.account'))->assertDontSeeText('Получать сообщения об играх?');
})->with([true, false]);

it('keeps the VK choice while a captain books and completes the connection after the signed callback', function () {
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'vk', 'provider_subject' => '405']);
    $show = route('games.show', $game);
    $this->actingAs($captain, 'participant')->post(route('play.notifications.onboarding'), [
        'decision' => 'allow', 'marketing' => '1', 'game_id' => $game->id,
    ])->assertRedirect($show)->assertSessionHas('play_vk_link');
    $code = session('play_vk_link.code');
    $captain->refresh();
    expect($captain->notification_status)->toBe(Participant::AWAITING_CHANNEL)
        ->and($captain->marketing_consent_at)->not->toBeNull();
    $this->actingAs($captain, 'participant')->get($show)->assertSee($code)->assertDontSeeText('Получать сообщения об играх?');
    $this->post(route('games.registrations.store', $game), captainForm($captain, ['notify' => '0']))->assertRedirect($show);
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->assertDatabaseHas('registration_deliveries', ['status' => 'blocked']);
    $captain->refresh();
    expect($captain->notification_status)->toBe(Participant::AWAITING_CHANNEL)
        ->and($captain->notification_link_hash)->not->toBeNull();

    $this->postJson(route('play.vk.webhook'), ['group_id' => 100, 'secret' => 'vk-callback-example', 'type' => 'message_new', 'object' => [
        'message' => ['from_id' => 405, 'peer_id' => 405, 'text' => $code],
    ]])->assertOk();
    expect($captain->refresh()->notification_status)->toBe(Participant::ENABLED);
    $this->assertDatabaseHas('registration_deliveries', ['status' => 'pending']);
});

it('opens Telegram to finish a saved choice and enables messages when Telegram grants access', function () {
    config()->set([
        'services.telegram.webhook_secret' => 'telegram-secret',
        'services.telegram.bot_username' => 'quiz_test_bot',
        'services.participant_notifications.telegram.bot_username' => 'quiz_test_bot',
    ]);
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'tg-pending', 'messenger_id' => '456']);
    $account = route('play.account', ['section' => 'games']);
    $this->actingAs($captain, 'participant')->post(route('play.notifications.onboarding'), ['decision' => 'allow'])
        ->assertRedirect($account);
    expect(session('play_telegram_link'))->toStartWith('https://t.me/quiz_test_bot?start=play_');
    $this->get($account)->assertSeeText('Откройте Telegram и нажмите «Запустить»');
    expect($captain->refresh()->notification_status)->toBe(Participant::AWAITING_CHANNEL);
    $this->postJson(route('telegram.webhook'), ['message' => [
        'chat' => ['id' => 456, 'type' => 'private'], 'from' => ['id' => 456], 'write_access_allowed' => ['from_request' => true],
    ]], ['X-Telegram-Bot-Api-Secret-Token' => 'telegram-secret'])->assertNoContent();

    $captain->refresh();
    expect($captain->notification_status)->toBe(Participant::ENABLED)
        ->and($captain->marketing_consent_at)->toBeNull();
});

it('sends confirmation once and reminds only registrations made before noon in Irkutsk', function () {
    $game = registrationGame();
    $venue = Venue::create(['name' => 'Новая площадка', 'address' => 'ул. Ленина, 15']);
    $telegramUrl = 'https://api.telegram.org/bot123456:example/sendMessage';
    Http::fake([$telegramUrl => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $early = Participant::create(['provider' => 'telegram', 'provider_subject' => 'early', 'messenger_id' => '101']);
    $late = Participant::create(['provider' => 'telegram', 'provider_subject' => 'late', 'messenger_id' => '102']);

    $this->travelTo(Carbon::parse('2026-12-09 03:59:00', 'UTC'));
    $this->actingAs($early, 'participant')->post(route('games.registrations.store', $game), captainForm($early, ['notify' => '1']));
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(1);
    $this->actingAs($early->fresh(), 'participant')->get(route('games.show', $game))->assertSeeText('Принято мессенджером');

    $this->travelTo(Carbon::parse('2026-12-09 04:01:00', 'UTC'));
    $this->actingAs($late, 'participant')->post(route('games.registrations.store', $game), captainForm($late, ['notify' => '1']));
    $game->update(['venue_id' => $venue->id]);
    $this->travelTo(Carbon::parse('2026-12-09 04:02:00', 'UTC'));
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request) => $request['chat_id'] === '101'
        && str_contains($request['text'], 'Завтра играем')
        && str_contains($request['text'], '10.12.2026 в 19:00, Новая площадка, ул. Ленина, 15')
        && str_contains($request['text'], route('games.show', $game)));
    $this->assertDatabaseCount('registration_deliveries', 3);
    expect(RegistrationDelivery::query()->where('status', 'sent')->count())->toBe(3);
});

it('skips an obsolete reminder and sends the new one on the day before the moved game', function () {
    $this->travelTo(Carbon::parse('2026-12-09 03:50:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'move', 'messenger_id' => '101']);
    $this->actingAs($captain, 'participant')->post(route('games.registrations.store', $game), captainForm($captain, ['notify' => '1']));
    $registration = GameRegistration::sole();
    $registration->deliveries()->create([
        'type' => RegistrationDelivery::REMINDER,
        'event_key' => "reminder:{$registration->id}:2026-12-10",
        'next_attempt_at' => '2026-12-09 04:00:00',
    ]);
    $game->update(['played_at' => '2026-12-11 19:00:00']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

    $this->travelTo(Carbon::parse('2026-12-09 04:02:00', 'UTC'));
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(1);
    $this->assertDatabaseHas('registration_deliveries', ['type' => 'reminder', 'status' => 'skipped', 'last_error' => 'event_changed']);

    $this->travelTo(Carbon::parse('2026-12-10 04:00:00', 'UTC'));
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(2);
    $this->assertDatabaseHas('registration_deliveries', ['event_key' => "reminder:{$registration->id}:2026-12-11", 'status' => 'sent']);
});

it('does not send for an opted-out captain or a cancelled game', function () {
    $this->travelTo(Carbon::parse('2026-12-09 03:50:00', 'UTC'));
    $game = registrationGame();
    $cancelled = $game->replicate();
    $cancelled->save();
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'cancel', 'messenger_id' => '101']);
    $this->actingAs($captain, 'participant')->post(route('games.registrations.store', $game), captainForm($captain, ['notify' => '0']));
    $this->post(route('games.registrations.store', $cancelled), captainForm($captain, ['notify' => '0']));
    $cancelled->removeFromSchedule();
    Http::fake();

    $this->travelTo(Carbon::parse('2026-12-09 04:00:00', 'UTC'));
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertNothingSent();
    $this->assertDatabaseHas('participants', ['id' => $captain->id, 'notification_status' => Participant::DISABLED]);
    $this->assertDatabaseHas('registration_deliveries', ['status' => 'blocked', 'last_error' => 'channel_not_enabled']);
    $this->assertDatabaseHas('registration_deliveries', ['status' => 'skipped', 'last_error' => 'event_cancelled']);
});

it('does not retry telegram when its response was lost', function () {
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'timeout', 'messenger_id' => '101']);
    $this->actingAs($captain, 'participant')->post(route('games.registrations.store', $game), captainForm($captain, ['notify' => '1']));
    Http::fake(['api.telegram.org/*' => Http::failedConnection()]);

    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->travel(3)->minutes();
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->assertDatabaseHas('registration_deliveries', ['status' => 'unknown', 'attempts' => 1, 'last_error' => 'telegram_connection']);
    $this->actingAs($captain->fresh(), 'participant')->get(route('games.show', $game))
        ->assertSeeText('Вы записаны')->assertSeeText('Результат не подтверждён');
});

it('retains a legacy free-text registration and does not repeat a confirmation already sent before the scenario switch', function () {
    $this->travelTo(Carbon::parse('2026-12-09 03:00:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'legacy', 'messenger_id' => '100']);
    $captain->forceFill(['notification_status' => Participant::ENABLED])->save();
    $registration = $game->websiteRegistrations()->create([
        'participant_id' => $captain->id, 'team_name' => 'Архивная команда', 'players_count' => 6,
        'captain_name' => 'Анна', 'captain_phone' => '79011234567',
    ]);
    $registration->deliveries()->create([
        'type' => RegistrationDelivery::CONFIRMATION, 'event_key' => "confirmation:{$registration->id}",
    ])->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

    $this->actingAs($captain, 'participant')->get(route('play.account'))->assertSeeText('Архивная команда');
    $this->travel(1)->hours();
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => str_contains($request['text'], 'Ждём команду «Архивная команда»'));
    expect($registration->deliveries()->where('status', 'sent')->count())->toBe(2);
});

it('links a private VK chat through a one-time code and retries a VK error with the same random id', function () {
    $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'vk', 'provider_subject' => '405']);
    $this->actingAs($captain, 'participant')->post(route('games.registrations.store', $game), captainForm($captain));
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->assertDatabaseHas('registration_deliveries', ['status' => 'blocked']);

    $this->post(route('play.notifications'), ['action' => 'connect', 'game_id' => $game->id])->assertRedirect(route('games.show', $game));
    $code = session('play_vk_link.code');
    $this->get(route('games.show', $game))->assertSee($code);
    $event = ['group_id' => 100, 'type' => 'message_new', 'object' => [
        'message' => ['from_id' => 123, 'peer_id' => 123, 'text' => $code],
    ]];
    $this->postJson(route('play.vk.webhook'), $event + ['secret' => 'wrong'])->assertForbidden();
    expect($captain->fresh()->messenger_id)->toBeNull();
    $this->postJson(route('play.vk.webhook'), $event + ['secret' => 'vk-callback-example'])->assertOk();
    expect($captain->fresh()->messenger_id)->toBe('123');
    data_set($event, 'object.message', ['from_id' => 456, 'peer_id' => 456, 'text' => $code]);
    $this->postJson(route('play.vk.webhook'), $event + ['secret' => 'vk-callback-example'])->assertOk();
    expect($captain->fresh()->messenger_id)->toBe('123');
    $this->postJson(route('play.vk.webhook'), ['group_id' => 100, 'type' => 'confirmation', 'secret' => 'vk-callback-example'])
        ->assertOk()->assertContent('confirmation-example');

    Http::fake([
        'api.vk.com/method/messages.isMessagesFromGroupAllowed' => Http::response(['response' => ['is_allowed' => 1]]),
        'api.vk.com/method/messages.send' => Http::sequence()->push(['error' => ['error_code' => 6]])->push(['response' => 321]),
    ]);
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->assertDatabaseHas('registration_deliveries', ['status' => 'pending', 'last_error' => 'vk_unavailable']);
    $this->travel(1)->minute();
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->assertDatabaseHas('registration_deliveries', ['status' => 'sent', 'attempts' => 2]);
    $requests = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/messages.send'))->values();
    expect($requests)->toHaveCount(2)
        ->and($requests[0][0]['peer_id'])->toBe('123')
        ->and($requests[0][0]['random_id'])->toBe($requests[1][0]['random_id']);
});
