<?php

use App\Livewire\Admin\BulkOutreach;
use App\Livewire\Admin\GameShow;
use App\Models\ClientMessage;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\RegistrationDelivery;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('rejects booking attempts from a Telegram login without verified access to private messages', function () {
    $this->travelTo(Carbon::parse('2026-12-09 07:00:00', 'UTC'));
    $game = registrationGame();
    $applicant = Participant::create([
        'provider' => 'telegram', 'provider_subject' => 'oidc-applicant', 'messenger_id' => '501',
    ]);
    $store = route('games.registrations.store', $game);
    $data = captainForm($applicant);

    $this->actingAs($applicant, 'participant')->post($store, $data)->assertSessionHas('registration_connection.ready', false);
    $this->post($store, $data + ['marketing' => 1])->assertSessionHas('registration_connection.ready', false);
    $applicant->forceFill(['notification_status' => Participant::ENABLED])->save();
    $this->post($store, $data)->assertSessionHas('registration_connection.ready', false);

    $this->assertDatabaseCount('game_registrations', 0);
    $this->assertDatabaseCount('registration_deliveries', 0);
    expect($applicant->refresh()->marketing_consent_at)->toBeNull();
});

it('links Telegram only to the applicant and keeps the announcements choice after revocation', function () {
    $this->travelTo(Carbon::parse('2026-12-09 07:00:00', 'UTC'));
    config()->set([
        'services.telegram.webhook_secret' => 'telegram-secret',
        'services.telegram.bot_username' => 'quiz_test_bot',
        'services.telegram.bot_token' => '123456:example',
        'services.participant_notifications.telegram.bot_username' => 'quiz_test_bot',
    ]);
    Http::fake(['api.telegram.org/*/sendMessage' => Http::response(['ok' => true])]);
    $game = registrationGame(['played_at' => '2026-12-10 12:00:00']);
    $applicant = Participant::create(['provider' => 'telegram', 'provider_subject' => 'applicant', 'messenger_id' => '501']);
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'captain', 'messenger_id' => '502']);
    $team = $captain->teams()->create(['current_name' => 'Космос']);
    $team->members()->attach($applicant);
    $data = captainForm(attributes: ['team_id' => $team->id, 'comment' => 'Нужен большой стол']);
    $store = route('games.registrations.store', $game);
    $this->actingAs($applicant, 'participant')->post($store, $data)->assertSessionHas('registration_connection.marketing', true);
    $url = session('registration_connection.link.url');
    expect($url)->toStartWith('https://t.me/quiz_test_bot?start=play_r_');
    $command = '/start '.str($url)->after('?start=');
    $this->get(route('games.show', $game))->assertSee('Открыть Telegram')->assertSee($data['comment']);
    foreach ([502, 501, 501] as $sender) {
        $this->postJson(route('telegram.webhook'), ['message' => [
            'chat' => ['id' => $sender, 'type' => 'private'], 'from' => ['id' => $sender], 'text' => $command,
        ]], ['X-Telegram-Bot-Api-Secret-Token' => 'telegram-secret'])->assertNoContent();
        $this->actingAs($applicant->refresh(), 'participant')->getJson(route('games.registrations.channel', $game))
            ->assertJsonPath('connected', $sender === 501);
        $this->assertDatabaseCount('game_registrations', 0);
    }

    Http::assertSent(fn (Request $request) => $request['chat_id'] === '501' && str_starts_with($request['text'], 'Чат подключён.'));
    Http::assertNotSent(fn (Request $request) => $request['chat_id'] === '502' && str_starts_with($request['text'], 'Чат подключён.'));
    expect($applicant->last_inbound_at)->toBeNull();

    $this->post($store, $data + ['marketing' => 1])->assertRedirect();
    expect($applicant->refresh()->marketing_consent_at)->not->toBeNull()
        ->and(GameRegistration::sole()->comment)->toBe($data['comment']);
    expect(RegistrationDelivery::where('type', 'confirmation')->pluck('recipient_id')->sort()->values()->all())->toBe([$applicant->id, $captain->id]);
    $this->assertDatabaseMissing('registration_deliveries', ['event_key' => 'reminder_today:'.GameRegistration::sole()->id.':2026-12-10']);
    expect(RegistrationDelivery::where('type', 'reminder')->count())->toBe(2);

    $this->post(route('play.profile'), ['marketing' => 0])->assertRedirect();
    $this->post(route('play.notifications'), ['action' => 'disable'])->assertRedirect();
    expect($applicant->refresh()->marketing_revoked_at)->not->toBeNull();
    $this->assertDatabaseHas('game_registrations', ['participant_id' => $applicant->id, 'cancelled_at' => null]);
    $next = $game->replicate();
    $next->save();
    $this->post(route('games.registrations.store', $next), $data)->assertSessionHas('registration_connection.marketing', false);
});

it('opens the registration chat from a bare Telegram start without a typed message', function () {
    $this->travelTo(Carbon::parse('2026-12-09 07:00:00', 'UTC'));
    config(['services.telegram.webhook_secret' => 'telegram-secret', 'services.telegram.bot_token' => '123456:example']);
    Http::fake(['api.telegram.org/*/sendMessage' => Http::failedConnection()]);
    $game = registrationGame();
    $participant = Participant::create(['provider' => 'telegram', 'provider_subject' => 'bare-start', 'messenger_id' => '505']);
    $form = captainForm($participant);
    $store = route('games.registrations.store', $game);
    $this->actingAs($participant, 'participant')->post($store, $form)->assertSessionHas('registration_connection.ready', false);
    $this->postJson(route('telegram.webhook'), ['message' => [
        'chat' => ['id' => 505, 'type' => 'private'], 'from' => ['id' => 505], 'text' => '/start', 'date' => now()->timestamp,
    ]], ['X-Telegram-Bot-Api-Secret-Token' => 'telegram-secret'])->assertNoContent();
    $this->actingAs($participant->refresh(), 'participant')->getJson(route('games.registrations.channel', $game))->assertJsonPath('connected', true);
    $this->post($store, $form + ['marketing' => 0])->assertRedirect();
    expect($participant->refresh()->canReceiveGameMessages())->toBeTrue()
        ->and($participant->last_inbound_at)->toBeNull()
        ->and($participant->marketing_consent_at)->toBeNull()
        ->and($participant->registrations()->count())->toBe(1);
});

it('previews game changes and rechecks the audience and service settings before delivery', function () {
    $this->travelTo(Carbon::parse('2026-12-09 10:00:00', 'UTC'));
    config()->set([
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
    ]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    Http::preventStrayRequests();
    $oldVenue = Venue::create(['name' => 'Старая площадка']);
    $newVenue = Venue::create(['name' => 'Новая площадка']);
    $game = registrationGame(['venue_id' => $oldVenue->id]);
    $applicant = confirmRegistrationChat(Participant::create(['provider' => 'telegram', 'provider_subject' => 'author', 'name' => 'Заявитель']));
    $captain = confirmRegistrationChat(Participant::create(['provider' => 'telegram', 'provider_subject' => 'captain', 'name' => 'Капитан']));
    $blocked = confirmRegistrationChat(Participant::create(['provider' => 'telegram', 'provider_subject' => 'blocked', 'name' => 'Недоступный']));
    $blocked->forceFill(['chat_revoked_at' => now()])->save();
    $captain->setMarketingChoice(true);
    $captain->save();
    $team = $captain->teams()->create(['current_name' => 'Комета']);
    $second = $blocked->teams()->create(['current_name' => 'Метеор']);
    foreach ([[$team, $applicant], [$second, $blocked]] as [$registeredTeam, $person]) {
        $game->websiteRegistrations()->create([
            'team_id' => $registeredTeam->id, 'participant_id' => $person->id, 'team_name' => $registeredTeam->current_name,
            'players_count' => 6, 'captain_name' => $person->name, 'captain_phone' => '79011234567',
        ]);
    }
    $game->updateSchedule(['played_at' => '2026-12-11 20:00:00', 'venue_id' => $newVenue->id], $game->played_at->toDateTimeString());
    $staff = User::factory()->create();
    $notice = Livewire::actingAs($staff, 'web')->test(GameShow::class, ['game' => $game->fresh()])
        ->assertSee('Сообщить участникам')->call('openGameNotice')
        ->assertSet('gameNoticeText', fn (string $text) => str_contains($text, '10.12.2026 в 19:00')
            && str_contains($text, '11.12.2026 в 20:00') && str_contains($text, $oldVenue->name) && str_contains($text, $newVenue->name))
        ->set('includeUnsubscribed', false)->call('previewGameNotice')->assertSee('Получателей · 1')
        ->set('includeUnsubscribed', true)->call('previewGameNotice')
        ->assertSee('Получателей · 2')->assertSee('Из них без подписки на анонсы · 1')
        ->assertSee('Недоступный')->assertSee('Разрешение на сообщения отозвано');
    $this->assertDatabaseCount('client_messages', 0);
    $notice->call('sendGameNotice')->assertHasNoErrors();
    expect(ClientMessage::where('kind', ClientMessage::GAME_NOTICE)->count())->toBe(2);

    $captain->forceFill(['notification_status' => Participant::DISABLED])->save();
    $finished = $game->replicate();
    $finished->played_at = '2026-12-01 19:00:00';
    $finished->save();
    $applicantTeam = $applicant->teams()->create(['current_name' => 'Полярная']);
    $finished->teams()->attach([$team->id, $applicantTeam->id], ['team_name_at_time' => 'Команда', 'players_count' => 6]);
    Livewire::test(BulkOutreach::class)->call('createCampaign')->call('toggleGame', $finished->id)->call('selectAll')
        ->set('channel', 'telegram')->set('versions.common.0.doc.content.0.content', [['type' => 'text', 'text' => 'Анонс новой игры']])
        ->call('go', 3)->call('review')->call('confirmCampaign')->assertHasNoErrors();
    $this->artisan('clients:deliver')->assertSuccessful();
    expect(ClientMessage::where('kind', 'campaign')->sole()->participant_id)->toBe($captain->id);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request['chat_id'] === $applicant->messenger_id && str_contains($request['text'], 'Новое время'));
    Http::assertSent(fn (Request $request) => $request['chat_id'] === $captain->messenger_id && str_contains($request['text'], 'Анонс новой игры'));
    $this->assertDatabaseHas('client_messages', ['participant_id' => $captain->id, 'kind' => ClientMessage::GAME_NOTICE, 'status' => 'blocked']);
    $this->assertDatabaseHas('game_registrations', ['participant_id' => $applicant->id, 'cancelled_at' => null]);
    $game->removeFromSchedule();
    expect($game->fresh()->notice_draft['body'])->toContain('отменена');
});
