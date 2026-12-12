<?php

use App\Livewire\Admin\PlayersCrud;
use App\Models\Game;
use App\Models\GameParticipation;
use App\Models\Participant;
use App\Models\Player;
use App\Models\Product;
use App\Models\RegistrationDelivery;
use App\Models\Team;
use App\Models\User;
use App\Services\ClientCommunications\ClientInbox;
use App\Services\ParticipantAuth\Provider;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('staff can delete a specific captain account without losing the team or registrations', function () {
    Storage::fake('local')->put('client-photos/deleted-account.jpg', 'photo');
    $staff = User::factory()->create();
    $player = Player::create(['name' => 'Карточка игрока']);
    $telegram = app(ClientInbox::class)->login(Provider::Telegram, [
        'provider_subject' => 'captain-telegram', 'messenger_id' => '100500', 'name' => 'Капитан из Telegram',
    ]);
    $telegram->forceFill(['player_id' => $player->id, 'notification_status' => Participant::ENABLED, 'marketing_consent_at' => now()])->save();
    $vk = Participant::create(['provider' => 'vk', 'provider_subject' => '100500']);
    $vk->forceFill(['player_id' => $player->id])->save();
    $team = Team::create(['current_name' => 'Команда капитана']);
    $team->forceFill(['captain_participant_id' => $telegram->id])->save();
    $team->members()->attach($vk->id);
    $product = Product::create(['name' => 'Квиз']);
    $game = Game::create([
        'product_id' => $product->id,
        'category_id' => $product->categories()->create(['name' => 'Классика'])->id,
        'name' => 'Ближайшая игра',
        'played_at' => now('Asia/Irkutsk')->addDay()->toDateTimeString(),
    ]);
    $registration = $game->websiteRegistrations()->create([
        'participant_id' => $telegram->id, 'team_id' => $team->id, 'team_name' => $team->current_name,
        'players_count' => 5, 'captain_name' => 'Контакт при записи', 'captain_phone' => '79000000000',
    ]);
    $attendance = GameParticipation::create([
        'game_id' => $game->id, 'team_id' => $team->id, 'team_name_at_time' => $team->current_name,
        'players_count' => 5, 'revenue' => 1000,
    ]);
    $attendance->forceFill(['website_registration_id' => $registration->id])->save();
    foreach ([$telegram->id, null, $vk->id] as $recipientId) {
        $registration->deliveries()->create([
            'recipient_id' => $recipientId, 'type' => RegistrationDelivery::REMINDER,
            'event_key' => 'reminder:'.($recipientId ?? 'legacy'), 'scheduled_for' => now(), 'next_attempt_at' => now(),
        ]);
    }
    $telegram->clientMessages()->create([
        'kind' => 'reply', 'event_key' => 'reply:deleted-account', 'occurred_at' => now(),
        'photos' => [['type' => 'local', 'path' => 'client-photos/deleted-account.jpg']],
    ]);

    Livewire::actingAs($staff)->test(PlayersCrud::class)
        ->set('view', 'accounts')
        ->assertSee('Капитан из Telegram')
        ->call('confirmAccountDeletion', $telegram->id)
        ->assertSee('Без капитана останутся команды')
        ->assertSee('Активных заявок с этого аккаунта')
        ->call('deleteAccount')
        ->assertSee('Аккаунт удалён');

    $this->assertModelMissing($telegram);
    $this->assertModelExists($player);
    $this->assertDatabaseHas('participants', ['id' => $vk->id, 'player_id' => $player->id]);
    $this->assertDatabaseHas('teams', ['id' => $team->id, 'captain_participant_id' => null]);
    expect($team->members()->whereKey($vk->id)->exists())->toBeTrue();
    $this->assertDatabaseHas('game_registrations', [
        'id' => $registration->id, 'participant_id' => null, 'team_id' => $team->id,
        'players_count' => 5, 'cancelled_at' => null, 'captain_phone' => '79000000000',
    ]);
    $this->assertDatabaseHas('game_participations', ['id' => $attendance->id, 'website_registration_id' => $registration->id]);
    $this->assertDatabaseMissing('client_messages', ['participant_id' => $telegram->id]);
    expect($registration->deliveries()->pluck('recipient_id')->all())->toBe([$vk->id]);
    Storage::disk('local')->assertMissing('client-photos/deleted-account.jpg');
    $this->actingAs($staff)->get(route('admin.games.show', $game))
        ->assertOk()->assertSeeText('Аккаунт заявителя удалён');

    $fresh = app(ClientInbox::class)->login(Provider::Telegram, [
        'provider_subject' => 'captain-telegram', 'messenger_id' => '100500', 'name' => 'Капитан из Telegram',
    ]);
    expect($fresh->id)->not->toBe($telegram->id)
        ->and($fresh->notification_status)->toBe(Participant::UNCONFIRMED)
        ->and($fresh->marketing_consent_at)->toBeNull()
        ->and($fresh->teams()->exists())->toBeFalse();
});

test('an unlinked account appears in the players section and can be deleted individually', function () {
    $telegram = Participant::create(['provider' => 'telegram', 'provider_subject' => 'free', 'name' => 'Свежий вход']);

    Livewire::actingAs(User::factory()->create())->withQueryParams(['view' => 'accounts'])->test(PlayersCrud::class)
        ->set('search', (string) $telegram->id)
        ->assertSee('Свежий вход')
        ->call('confirmAccountDeletion', $telegram->id)
        ->call('deleteAccount')
        ->assertDontSee('Свежий вход');

    $this->assertModelMissing($telegram);
});
