<?php

use App\Livewire\Admin\CurrentRegistration;
use App\Livewire\Admin\GamesCrud;
use App\Livewire\Admin\GameShow;
use App\Models\Game;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

function registrationGame(array $attributes = []): Game
{
    $product = Product::create(['name' => 'Квиз']);
    $category = $product->categories()->create(['name' => 'Классика']);

    return Game::create($attributes + [
        'name' => 'Вечерняя игра',
        'product_id' => $product->id,
        'category_id' => $category->id,
        'played_at' => '2026-12-10 19:00:00',
        'actual_revenue' => 1300,
    ]);
}

function captainForm(?Participant $captain = null, array $attributes = []): array
{
    $team = $captain?->teams()->first() ?? $captain?->teams()->create(['current_name' => 'Команда '.$captain->provider_subject]);

    return $attributes + ['team_id' => $team?->id, 'players_count' => 6, 'captain_name' => ' Анна ', 'captain_phone' => '8 (901) 123-45-67'];
}

function confirmRegistrationChat(Participant $participant): Participant
{
    $participant->forceFill([
        'messenger_id' => $participant->messenger_id ?? (string) (1000 + $participant->id),
        'chat_allowed_at' => now('UTC'),
        'notification_status' => Participant::ENABLED,
    ])->save();

    return $participant;
}

test('a participant can sign up from the cabinet, with validation and an idempotent result', function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:59:59', 'UTC'));
    $game = registrationGame();
    $show = route('games.show', $game);
    $submit = route('games.registrations.store', $game);

    $this->post($submit, captainForm())->assertRedirect($show);
    $this->assertDatabaseCount('game_registrations', 0);

    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'captain-1', 'name' => 'Анна']);
    confirmRegistrationChat($captain);
    $this->actingAs($captain, 'participant');
    $this->get(route('play.account'))->assertOk()->assertSeeText('Ближайшие игры')->assertSee(route('games.show', $game));
    $this->get($show)->assertOk()->assertSeeText('Создать команду')->assertSeeText('Найти команду');
    $this->from($show)->post($submit, ['team_name' => 'Чужая', 'captain_phone' => '89011234567', 'players_count' => 6, 'captain_name' => 'Анна'])
        ->assertSessionHasErrors('team_id');
    $this->post(route('play.teams.store'), ['name' => 'Команда Комета', 'game_id' => $game->id])
        ->assertRedirect(route('games.show', ['game' => $game, 'team' => $captain->teams()->sole()->id]));
    $this->get($show)->assertOk()->assertSeeText('Записать команду')->assertSee('value="Анна"', false);

    $this->from($show)->post($submit, captainForm($captain, ['players_count' => 0, 'captain_name' => '  ', 'captain_phone' => 'буквы']))
        ->assertRedirect($show)->assertSessionHasErrors(['players_count', 'captain_name', 'captain_phone']);

    $another = $captain->teams()->create(['current_name' => 'Другая команда']);
    $this->post($submit, captainForm($captain, ['participant_id' => 999, 'cancelled_at' => now(), 'captain_phone' => '+7 (901) 123-45-67']))
        ->assertRedirect($show);
    $this->post($submit, captainForm($captain, ['players_count' => 10, 'team_id' => $another->id]))->assertRedirect($show);
    $this->assertDatabaseHas('game_registrations', [
        'participant_id' => $captain->id, 'game_id' => $game->id, 'team_name' => 'Команда Комета',
        'players_count' => 6, 'captain_name' => 'Анна', 'captain_phone' => '79011234567', 'cancelled_at' => null,
    ]);
    $this->assertDatabaseCount('game_registrations', 1);
    $this->assertDatabaseHas('registration_deliveries', ['type' => 'confirmation', 'status' => 'pending']);
    $this->assertDatabaseCount('registration_deliveries', 1);
    $this->assertDatabaseCount('game_participations', 0);
    expect((float) $game->refresh()->actual_revenue)->toBe(1300.0);

    $this->get($show)->assertSeeText('Команда записана')->assertSeeText('Команда Комета');
    $this->get(route('play.account'))->assertSeeText('Моя заявка')->assertSeeText('Команда Комета');

    $this->travelTo(Carbon::parse('2026-12-10 11:00:00', 'UTC'));
    $this->get($show)->assertSeeText('Команда записана');
    $this->get(route('play.account'))->assertSeeText('Команда Комета')->assertSeeText('Пока нет предстоящих игр');

    $other = Participant::create(['provider' => 'vk', 'provider_subject' => '103']);
    $this->actingAs($other, 'participant');
    $this->get($show.'?participant_id='.$captain->id)->assertSeeText('Запись закрыта')->assertDontSeeText('Команда Комета');
    $this->post($submit, captainForm())->assertRedirect($show);
    $this->assertDatabaseCount('game_registrations', 1);
    $this->get(route('play.account'))->assertDontSeeText('Команда Комета');
});

test('a captain adds a required phone at booking and can edit it for future bookings', function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    $game = registrationGame();
    $nextGame = $game->replicate();
    $nextGame->save();
    $captain = Participant::create(['provider' => 'vk', 'provider_subject' => 'captain-phone', 'name' => 'Анна']);
    confirmRegistrationChat($captain);
    $profile = route('play.account', ['section' => 'profile']);
    $signup = route('games.show', $game);
    $submit = route('games.registrations.store', $game);
    $form = captainForm($captain);
    unset($form['captain_phone']);

    $this->actingAs($captain, 'participant')->get($profile)->assertSeeText('Добавить телефон');
    $this->from($signup)->post($submit, $form)->assertRedirect($signup)
        ->assertSessionHasErrors(['captain_phone' => 'Укажите телефон капитана.']);
    expect($game->websiteRegistrations()->exists())->toBeFalse();
    expect($captain->refresh()->phone)->toBeNull();

    $this->post($submit, $form + ['captain_phone' => '8 (901) 123-45-67'])->assertRedirect($signup);
    expect($captain->refresh()->phone)->toBe('79011234567');
    expect($game->websiteRegistrations()->sole()->captain_phone)->toBe('79011234567');
    $this->actingAs($captain, 'participant')->get($profile)->assertSeeText('+7 901 123-45-67')->assertSeeText('Изменить');

    $this->post(route('play.profile'), ['marketing' => true])->assertRedirect($profile);
    expect($captain->refresh()->phone)->toBe('79011234567');
    $this->from($profile)->post(route('play.profile'), ['phone' => ''])->assertSessionHasErrors('phone');
    expect($captain->refresh()->phone)->toBe('79011234567');

    $nextSignup = route('games.show', $nextGame);
    $this->post(route('play.profile'), ['phone' => '+7 902 345-67-89', 'game_id' => $nextGame->id])
        ->assertRedirect($nextSignup);
    expect($captain->refresh()->marketing_consent_at)->not->toBeNull();
    $this->get($nextSignup)->assertSeeText('+7 902 345-67-89')->assertDontSee('name="captain_phone"', false);
    $this->post(route('games.registrations.store', $nextGame), $form)->assertRedirect($nextSignup);
    expect($nextGame->websiteRegistrations()->sole()->captain_phone)->toBe('79023456789');
    expect($game->websiteRegistrations()->sole()->captain_phone)->toBe('79011234567');
});

test('a captain can save, edit and clear a private registration comment before the game starts', function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'vk', 'provider_subject' => 'captain-with-comment', 'name' => 'Анна']);
    confirmRegistrationChat($captain);
    $form = captainForm($captain);
    $show = route('games.show', $game);
    $store = route('games.registrations.store', $game);
    $update = route('games.registrations.update', $game);
    $firstComment = "Мы играем впервые.\nУ нас именинник <Антон>!";

    $this->actingAs($captain, 'participant')->get(route('play.account'))
        ->assertOk()->assertSee($show);
    $this->get($show)->assertSeeHtml('name="comment"')->assertSeeHtml('maxlength="500"');
    $this->from($show)->post($store, $form + ['comment' => str_repeat('я', 501)])
        ->assertRedirect($show)->assertSessionHasErrors('comment');
    $this->assertDatabaseCount('game_registrations', 0);

    $this->post($store, $form + ['comment' => $firstComment])->assertRedirect($show);
    $registration = GameRegistration::sole();
    expect($registration->comment)->toBe($firstComment);
    $this->get(route('play.account'))->assertSeeText('Моя заявка')->assertSee($show);
    $this->get($show)->assertSeeText('Сохранить комментарий')->assertSee($firstComment);

    $other = Participant::create(['provider' => 'vk', 'provider_subject' => 'another-captain']);
    $this->actingAs($other, 'participant')->get($show)->assertDontSee($firstComment);
    $this->patch($update, ['action' => 'comment', 'comment' => 'Чужой текст'])->assertNotFound();

    $staff = User::factory()->create();
    Livewire::actingAs($staff, 'web')->test(CurrentRegistration::class)
        ->assertDontSee('Мы играем впервые.')
        ->call('toggleGame', $game->id)->assertSee('Комментарий')
        ->assertSee($firstComment)->assertDontSeeHtml('<Антон>');
    $this->get(route('admin.games.show', $game))->assertOk()
        ->assertSeeText('Комментарий')->assertSee($firstComment)->assertDontSeeHtml('<Антон>');

    $updatedComment = str_repeat('я', 500);
    $this->actingAs($captain, 'participant')->patch($update, ['action' => 'comment', 'comment' => $updatedComment, 'players_count' => 17])
        ->assertRedirect($show)->assertSessionHas('play_status', 'Комментарий сохранён.');
    expect($registration->refresh()->comment)->toBe($updatedComment);
    expect($registration->players_count)->toBe(6);
    $this->from($show)->patch($update, ['action' => 'comment', 'comment' => ['array']])->assertSessionHasErrors('comment');
    expect($registration->refresh()->comment)->toBe($updatedComment);

    $this->patch($update, ['action' => 'comment', 'comment' => ' '])
        ->assertRedirect($show)->assertSessionHas('play_status', 'Комментарий удалён.');
    expect($registration->refresh()->comment)->toBeNull();
    $this->assertDatabaseCount('registration_deliveries', 1);

    $this->travelTo(Carbon::parse('2026-12-10 11:00:00', 'UTC'));
    $this->get($show)->assertDontSeeText('Сохранить комментарий');
    $this->patch($update, ['action' => 'comment', 'comment' => 'Правка после старта'])->assertRedirect($show);
    expect($registration->refresh()->comment)->toBeNull();
});

test('staff can manage a website registration and cancelling a game retains its contacts', function () {
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    $game = registrationGame();
    $person = Participant::create(['provider' => 'vk', 'provider_subject' => '123']);
    confirmRegistrationChat($person);
    $this->actingAs($person, 'participant')->post(route('games.registrations.store', $game), captainForm($person))->assertRedirect();
    $registration = GameRegistration::sole();

    $staff = User::factory()->create();
    $admin = Livewire::actingAs($staff, 'web')->test(GameShow::class, ['game' => $game]);
    $admin->assertSee('Заявки с сайта (1)')->assertSee('+79011234567')
        ->call('editWebsiteRegistration', $registration->id)
        ->set('websiteRegistrationPlayers', '7')
        ->call('saveWebsiteRegistration')->assertHasNoErrors()
        ->assertSee('Игроков в действующих заявках: 7')
        ->call('setWebsiteRegistrationCancelled', $registration->id, true)
        ->assertSee('Заявка отменена')
        ->assertSee('Игроков в действующих заявках: 0')
        ->call('setWebsiteRegistrationCancelled', $registration->id, false)
        ->assertSee('Игроков в действующих заявках: 7');

    Livewire::test(GamesCrud::class)->call('delete', $game->id)->assertHasNoErrors();
    expect($game->refresh()->cancelled_at)->not->toBeNull()
        ->and($game->cancellation_reason)->toBe('organizer');
    $this->assertDatabaseHas('game_registrations', ['id' => $registration->id, 'players_count' => 7]);

    $admin = Livewire::test(GameShow::class, ['game' => $game]);
    $admin->assertSee('Игра отменена организатором.')->assertSee('+79011234567')
        ->call('restoreGame')->assertDontSee('Игра отменена организатором.')
        ->call('delete')->assertSee('Игра отменена организатором.');
    $this->assertDatabaseHas('game_registrations', ['id' => $registration->id, 'game_id' => $game->id]);
});
