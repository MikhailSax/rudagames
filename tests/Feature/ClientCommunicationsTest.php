<?php

use App\Livewire\Admin\ClientChat;
use App\Livewire\Admin\GameShow;
use App\Livewire\Admin\MessageScenarios;
use App\Models\ClientMessage;
use App\Models\GameRegistration;
use App\Models\MessageScenario;
use App\Models\Participant;
use App\Models\RegistrationDelivery;
use App\Models\Team;
use App\Models\User;
use App\Services\ClientCommunications\AttendanceReport;
use App\Services\ClientCommunications\ClientInbox;
use App\Services\ParticipantAuth\Provider;
use App\Services\RegistrationNotifications\NotificationChannel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    config()->set([
        'services.telegram.webhook_secret' => 'telegram-secret',
        'services.telegram.bot_username' => 'quiz_test_bot',
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
        'services.participant_notifications.telegram.bot_username' => 'quiz_test_bot',
        'services.participant_notifications.vk.group_id' => '100',
        'services.participant_notifications.vk.group_token' => 'example',
        'services.participant_notifications.vk.callback_secret' => 'vk-secret',
    ]);
    Http::preventStrayRequests();
});

it('allows a captain to change the party size and book again without granting access to a CRM team', function () {
    $this->travelTo(Carbon::parse('2026-12-10 08:00:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'account']);
    confirmRegistrationChat($captain);
    $crmTeam = Team::create(['current_name' => 'Команда Комета', 'phone' => '79011234567']);

    $this->actingAs($captain, 'participant');
    $this->post(route('play.profile'), ['phone' => '89011234567', 'marketing' => false])->assertRedirect();
    $this->get(route('play.account', ['section' => 'teams']))->assertDontSeeText($crmTeam->current_name);
    $submit = route('games.registrations.store', $game);
    $this->post($submit, captainForm($captain, ['team_id' => $crmTeam->id]))->assertSessionHasErrors('team_id');
    $this->post($submit, captainForm($captain))->assertRedirect();
    $update = route('games.registrations.update', $game);
    $this->patch($update, ['action' => 'players', 'players_count' => 9])->assertRedirect();
    $this->get(route('play.account'))->assertSeeText('Игроков 9');
    $this->patch($update, ['action' => 'cancel'])->assertRedirect();
    $this->get(route('play.account'))->assertDontSeeText('Вы записаны')->assertSeeText('Заявка отменена');
    $team = $captain->teams()->create(['current_name' => 'Новая команда']);
    $this->post($submit, captainForm($captain, ['team_id' => $team->id]))->assertRedirect();
    expect(GameRegistration::sole())->team_id->toBe($team->id)->revision->toBe(2);
    expect(RegistrationDelivery::count())->toBe(2);
});

it('shows authenticated inbound photos, a staff reply and automatic confirmation in one channel history', function (Provider $provider) {
    $this->travelTo(Carbon::parse('2026-12-10 07:00:00', 'UTC'));
    $game = registrationGame();
    $inbox = app(ClientInbox::class);
    $contact = $inbox->login($provider, ['provider_subject' => '321', 'name' => 'Капитан', 'messenger_id' => $provider === Provider::Telegram ? '321' : null]);
    $contact->update(['messenger_id' => '321']);
    confirmRegistrationChat($contact);
    Http::fake(['api.vk.com/method/messages.isMessagesFromGroupAllowed' => Http::response(['response' => ['is_allowed' => 1]])]);
    $this->actingAs($contact, 'participant')->post(route('games.registrations.store', $game), captainForm($contact));
    $this->post(route('games.contact', $game))->assertRedirect($provider === Provider::Telegram ? 'https://t.me/quiz_test_bot?start=organizer' : 'https://vk.me/club100');
    $this->travel(1)->minute();
    if ($provider === Provider::Telegram) {
        $event = ['message' => ['message_id' => 17, 'chat' => ['id' => 321, 'type' => 'private'], 'from' => ['id' => 321],
            'caption' => 'Наше фото', 'photo' => [['file_id' => 'telegram-photo']]]];
        foreach (range(1, 2) as $attempt) {
            $this->postJson(route('telegram.webhook'), $event, ['X-Telegram-Bot-Api-Secret-Token' => 'telegram-secret'])->assertNoContent();
        }
    } else {
        $event = ['type' => 'message_new', 'group_id' => 100, 'secret' => 'vk-secret', 'object' => [
            'message' => ['from_id' => 321, 'peer_id' => 321, 'conversation_message_id' => 17, 'text' => 'Наше фото',
                'attachments' => [['type' => 'photo', 'photo' => ['sizes' => [['url' => 'https://sun9.userapi.com/photo.jpg', 'width' => 500]]]]]],
        ]];
        foreach (range(1, 2) as $attempt) {
            $this->postJson(route('play.vk.webhook'), $event)->assertOk();
        }
    }
    $incoming = ClientMessage::where('kind', 'incoming')->sole();
    expect($incoming->participant_id)->toBe($contact->id)->and($incoming->game_id)->toBe($game->id);
    expect($inbox->login($provider, ['provider_subject' => '321', 'name' => 'Капитан', 'messenger_id' => '321'])->id)->toBe($contact->id);
    $contact->refresh()->forceFill(['notification_status' => Participant::ENABLED])->save();
    Http::fake([
        'api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        'api.vk.com/method/messages.isMessagesFromGroupAllowed' => Http::response(['response' => ['is_allowed' => 1]]),
        'api.vk.com/method/messages.send' => Http::response(['response' => 42]),
    ]);

    $this->travel(1)->minute();
    $chat = Livewire::actingAs(User::factory()->create(), 'web')->test(ClientChat::class);
    $chat->call('open', $contact->id)->set('reply', 'Спасибо за фото')->call('send')
        ->assertHasNoErrors()->assertSee('Принято мессенджером');
    expect($contact->clientMessages()->where('kind', 'reply')->sole()->status)->toBe('sent');
    Http::assertSentCount($provider === Provider::Telegram ? 1 : 2);
    $this->artisan('clients:deliver')->assertSuccessful();
    $this->travel(1)->minute();
    $this->artisan('registrations:deliver')->assertSuccessful();
    $html = $chat->call('$refresh')->html();
    expect($html)->toContain($game->name, $provider->label(), 'Принято мессенджером', route('admin.client-photo', [$incoming->id, 0]))
        ->toMatch('/Наше фото.*Спасибо за фото.*Подтверждение записи/su');
    Http::assertSentCount($provider === Provider::Telegram ? 3 : 6);
    expect($contact->clientMessages()->where('kind', 'welcome')->sole()->status)->toBe('sent');
})->with([Provider::Telegram, Provider::VK]);

it('opens a Telegram contact on the first direct message and keeps it when that person logs in', function () {
    $this->postJson(route('telegram.webhook'), ['message' => ['message_id' => 1, 'chat' => ['id' => 321, 'type' => 'private'],
        'from' => ['id' => 321], 'text' => 'Добрый день']], ['X-Telegram-Bot-Api-Secret-Token' => 'telegram-secret'])->assertNoContent();
    $before = Participant::sole();
    $after = app(ClientInbox::class)->login(Provider::Telegram, ['provider_subject' => 'oidc-sub', 'name' => 'Капитан', 'messenger_id' => '321']);
    expect($after->id)->toBe($before->id)
        ->and(Participant::count())->toBe(1)
        ->and($after->clientMessages()->where('kind', 'incoming')->sole()->body)->toBe('Добрый день');
});

it('reuses the Telegram account when the same user signs in through a different bot', function () {
    $previous = Participant::create(['provider' => 'telegram', 'provider_subject' => 'old-bot-subject', 'messenger_id' => '321']);
    $previous->teams()->create(['current_name' => 'Комета']);

    $current = app(ClientInbox::class)->login(Provider::Telegram, [
        'provider_subject' => 'new-bot-subject', 'name' => 'Капитан', 'messenger_id' => '321',
    ]);

    expect($current->id)->toBe($previous->id)
        ->and($current->provider_subject)->toBe('new-bot-subject')
        ->and($current->teams()->sole()->current_name)->toBe('Комета')
        ->and(Participant::count())->toBe(1);
});

it('lets the current Telegram account confirm a registration link when a historical duplicate exists', function () {
    $other = Participant::create(['provider' => 'telegram', 'provider_subject' => 'old-bot-subject', 'messenger_id' => '321']);
    $other->teams()->create(['current_name' => 'Историческая команда']);
    $participant = Participant::create(['provider' => 'telegram', 'provider_subject' => 'current-bot-subject', 'messenger_id' => '321']);
    $notifications = app(NotificationChannel::class);
    $link = $notifications->connect($participant, registration: true);

    $current = app(ClientInbox::class)->login(Provider::Telegram, [
        'provider_subject' => 'current-bot-subject', 'name' => null, 'messenger_id' => '321',
    ]);
    $this->postJson(route('telegram.webhook'), ['message' => [
        'chat' => ['id' => 321, 'type' => 'private'], 'from' => ['id' => 321], 'text' => '/start '.$link['code'],
    ]], ['X-Telegram-Bot-Api-Secret-Token' => 'telegram-secret'])->assertNoContent();

    expect($current->id)->toBe($participant->id)
        ->and($current->refresh()->hasAvailableMessengerChat())->toBeTrue()
        ->and($other->refresh()->messenger_id)->toBeNull()
        ->and($other->teams()->sole()->current_name)->toBe('Историческая команда');
});

it('sends staff photos and serves them only in the authenticated admin panel', function (Provider $provider) {
    Storage::fake('local');
    Http::fake([
        'api.telegram.org/*/sendPhoto' => Http::response(['ok' => true, 'result' => ['message_id' => 12]]),
        'api.vk.com/method/messages.isMessagesFromGroupAllowed' => Http::response(['response' => ['is_allowed' => 1]]),
        'api.vk.com/method/photos.getMessagesUploadServer' => Http::response(['response' => ['upload_url' => 'https://upload.userapi.com/photo']]),
        'upload.userapi.com/*' => Http::response(['server' => 42, 'photo' => 'image', 'hash' => 'valid']),
        'api.vk.com/method/photos.saveMessagesPhoto' => Http::response(['response' => [['owner_id' => -100, 'id' => 42]]]),
        'api.vk.com/method/messages.send' => Http::response(['response' => 42]),
    ]);
    $contact = Participant::create(['provider' => $provider, 'provider_subject' => '103', 'messenger_id' => '103']);
    $contact->forceFill(['last_inbound_at' => now()])->save();
    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6zYQAAAAASUVORK5CYII=');
    Livewire::actingAs(User::factory()->create(), 'web')->test(ClientChat::class)
        ->call('open', $contact->id)->set('photo', UploadedFile::fake()->createWithContent('photo.png', $bytes))
        ->call('send')->assertHasNoErrors()->assertSee('Принято мессенджером');
    $this->artisan('clients:deliver')->assertSuccessful();
    $message = ClientMessage::sole();
    expect($message->status)->toBe('sent');
    $photoUrl = route('admin.client-photo', [$message->id, 0]);
    $this->get($photoUrl)->assertOk()->assertHeader('content-type', 'image/png');
    auth('web')->logout();
    $this->actingAs($contact, 'participant')->get($photoUrl)->assertRedirect(route('login'));
})->with([Provider::Telegram, Provider::VK]);

it('retries an immediate staff reply through the scheduled outbox after a temporary limit', function () {
    Http::fake(['api.telegram.org/*/sendMessage' => Http::sequence()
        ->push(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 90]], 429)
        ->push(['ok' => true, 'result' => ['message_id' => 1]])]);
    $contact = Participant::create(['provider' => Provider::Telegram, 'provider_subject' => '103', 'messenger_id' => '103']);
    $contact->forceFill(['last_inbound_at' => now('UTC')])->save();

    Livewire::actingAs(User::factory()->create(), 'web')->test(ClientChat::class)
        ->call('open', $contact->id)->set('reply', 'Увидимся на игре')
        ->call('send')->assertHasNoErrors()->assertSee('В очереди');
    Http::assertSentCount(1);
    $message = ClientMessage::sole();
    expect($message->status)->toBe('pending')->and($message->attempts)->toBe(1);
    $this->travel(89)->seconds();
    $this->artisan('clients:deliver')->assertSuccessful();
    Http::assertSentCount(1);

    $this->travel(1)->seconds();
    $this->artisan('clients:deliver')->assertSuccessful();
    $this->artisan('clients:deliver')->assertSuccessful();
    Http::assertSentCount(2);
    expect($message->refresh()->status)->toBe('sent')->and($message->attempts)->toBe(2);
});

it('uses a staff-created extra reminder and rechecks cancellations and scenario switches', function () {
    $this->travelTo(Carbon::parse('2026-12-10 07:00:00', 'UTC'));
    $game = registrationGame();
    $early = Participant::create(['provider' => 'telegram', 'provider_subject' => 'yes', 'messenger_id' => '101']);
    $cancelled = Participant::create(['provider' => 'telegram', 'provider_subject' => 'no', 'messenger_id' => '102']);
    foreach ([$early, $cancelled] as $contact) {
        confirmRegistrationChat($contact);
        $this->actingAs($contact, 'participant')->post(route('games.registrations.store', $game), captainForm($contact));
    }
    $this->patch(route('games.registrations.update', $game), ['action' => 'cancel']);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]])]);
    $this->artisan('registrations:deliver')->assertSuccessful();
    $edit = Livewire::actingAs(User::factory()->create(), 'web')->test(MessageScenarios::class)
        ->call('create')->set('name', 'За два часа')->set('event', 'reminder')
        ->set('timing', 'minutes')->set('offset', '120')->set('template', 'Скоро игра, {team}!')->call('save')->assertHasNoErrors();
    $scenario = MessageScenario::where('name', 'За два часа')->sole();
    $this->travelTo(Carbon::parse('2026-12-10 08:59:00', 'UTC'));
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(1);
    $edit->call('toggle', $scenario->id);
    $this->travel(1)->minute();
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(1);
    $edit->call('toggle', $scenario->id);
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(2);
    $this->assertDatabaseHas('registration_deliveries', ['scenario_id' => $scenario->id, 'status' => 'sent']);
});

it('sends after a timely report and waits for staff when a report or match arrived late', function () {
    $this->travelTo(Carbon::parse('2026-12-10 08:00:00', 'UTC'));
    $timely = registrationGame();
    $late = $timely->replicate();
    $late->save();
    $scenario = MessageScenario::create([
        'name' => 'Благодарность', 'event' => 'after_game', 'audience' => 'attended', 'timing' => 'calendar',
        'offset' => 1, 'local_time' => '12:00', 'template' => 'Спасибо, {team}!',
    ])->refresh();

    $captains = [];
    foreach ([101 => 'Комета', 102 => 'Неявка', 103 => 'Команда с другим названием'] as $peer => $name) {
        $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => (string) $peer, 'messenger_id' => (string) $peer]);
        $captain->forceFill(['notification_status' => Participant::ENABLED])->save();
        $team = $captain->teams()->create(['current_name' => $name]);
        foreach ([$timely, $late] as $game) {
            $game->websiteRegistrations()->create(['participant_id' => $captain->id, 'team_id' => $team->id,
                'team_name' => $name, 'players_count' => 6, 'captain_name' => 'Капитан', 'captain_phone' => '79011234567']);
        }
        $captains[$peer] = $captain;
    }
    $reportTeam = Team::create(['current_name' => 'Комета (отчёт)']);
    $unmatched = Team::create(['current_name' => 'Под другим названием']);
    $this->travelTo(Carbon::parse('2026-12-11 03:00:00', 'UTC'));
    $confirmed = $timely->participations()->create(['team_id' => $reportTeam->id, 'team_name_at_time' => 'Комета', 'players_count' => 5, 'revenue' => 0]);
    $manualMatch = $timely->participations()->create(['team_id' => $unmatched->id, 'team_name_at_time' => $unmatched->current_name, 'players_count' => 6, 'revenue' => 0]);
    $absent = $timely->participations()->create([
        'team_id' => $captains[102]->teams()->sole()->id, 'team_name_at_time' => 'Неявка', 'players_count' => 0, 'revenue' => 0,
    ]);
    app(AttendanceReport::class)->confirm($timely, [$confirmed->id, $manualMatch->id, $absent->id]);
    $this->artisan('teams:recalculate-profiles')->assertSuccessful();
    expect($captains[101]->teams()->sole()->favorite_product_id)->toBe($timely->product_id);
    expect($captains[102]->teams()->sole()->favorite_product_id)->toBeNull();

    $this->travelTo(Carbon::parse('2026-12-11 07:00:00', 'UTC'));
    $lateRow = $late->participations()->create(['team_id' => $reportTeam->id, 'team_name_at_time' => 'Комета', 'players_count' => 5, 'revenue' => 0]);
    app(AttendanceReport::class)->confirm($late, [$lateRow->id]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $this->artisan('clients:deliver')->assertSuccessful();
    expect(ClientMessage::where('status', 'sent')->sole()->participant_id)->toBe($captains[101]->id);

    $user = User::factory()->create();
    Livewire::actingAs($user, 'web')->test(GameShow::class, ['game' => $timely->fresh()])
        ->assertSee('Нужно сопоставить с заявкой')
        ->assertSee('Подтверждённая неявка')
        ->call('matchReportRow', $manualMatch->id, (string) $timely->websiteRegistrations()->whereBelongsTo($captains[103])->sole()->id)
        ->assertHasNoErrors();
    $this->artisan('clients:deliver')->assertSuccessful();
    Http::assertSentCount(1);

    foreach ([$timely, $late] as $game) {
        Livewire::test(GameShow::class, ['game' => $game->fresh()])->call('queueAfterGame', $scenario->id)
            ->assertSee('Сообщений в очереди: 1')->assertHasNoErrors();
    }
    $this->artisan('clients:deliver')->assertSuccessful();
    $this->artisan('clients:deliver')->assertSuccessful();
    expect(ClientMessage::where('status', 'sent')->pluck('participant_id')->all())->toBe([$captains[101]->id, $captains[103]->id, $captains[101]->id]);
    Http::assertSentCount(3);
});
