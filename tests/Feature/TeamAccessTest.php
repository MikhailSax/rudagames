<?php

use App\Livewire\Admin\GameShow;
use App\Livewire\Admin\PlayersCrud;
use App\Livewire\Admin\TeamsCrud;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\Player;
use App\Models\RegistrationDelivery;
use App\Models\Team;
use App\Models\TeamAccessRequest;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('lets staff select the existing CRM team for a claim and preserves its history', function () {
    $this->travelTo(Carbon::parse('2026-12-08 08:00:00', 'UTC'));
    $game = registrationGame();
    $team = Team::create(['current_name' => 'Комета', 'captain_name' => 'Ирина', 'phone' => '89011230001']);
    $duplicate = DB::table('teams')->insertGetId(['current_name' => 'КОМЕТА']);
    $participation = $game->participations()->create([
        'team_id' => $team->id, 'team_name_at_time' => $team->current_name, 'players_count' => 6, 'revenue' => 1500,
    ]);
    $applicant = Participant::create(['provider' => 'vk', 'provider_subject' => '100', 'name' => 'Никита']);
    $applicant->forceFill(['messenger_id' => '100', 'notification_status' => Participant::ENABLED])->save();
    $page = route('play.account', ['section' => 'teams', 'game' => $game->id]);
    $claim = ['name' => 'комета', 'game_id' => $game->id, 'kind' => 'claim'];
    $this->actingAs($applicant, 'participant')->post(route('play.teams.store'), $claim)->assertRedirect($page);
    $this->get($page)->assertSeeText('Это моя команда')->assertSeeText('Как нам понять, что это ваша команда?')
        ->assertDontSeeText('Позвонить организатору')->assertDontSeeText('89011230001');
    $this->followingRedirects()->post(route('play.team-access.store'), $claim)
        ->assertOk()->assertSeeText('Расскажите, как мы можем узнать вашу команду.');
    $claim['explanation'] = 'Мы играли на первой игре в декабре.';
    $this->post(route('play.team-access.store'), $claim)->assertRedirect($page);
    $this->post(route('play.team-access.store'), $claim)->assertRedirect($page);
    $access = TeamAccessRequest::query()->sole();
    expect($team->fresh()->captain_participant_id)->toBeNull();
    $this->get($page)->assertSeeText('На рассмотрении');

    $staff = User::factory()->create();
    Livewire::actingAs($staff, 'web')->test(TeamsCrud::class)
        ->assertSee($claim['explanation'])->assertSee('Последние игры')
        ->call('reviewClaim', $access->id, true)->assertHasErrors('claimTeam')
        ->set('claimTeams.'.$access->id, $team->id)->call('reviewClaim', $access->id, true)
        ->assertSee('Капитан подтверждён.');
    expect($team->fresh()->captain_participant_id)->toBe($applicant->id)
        ->and(Team::findOrFail($duplicate)->captain_participant_id)->toBeNull()
        ->and($participation->fresh()->team_id)->toBe($team->id)
        ->and($team->fresh()->phone)->toBe('89011230001')
        ->and($access->fresh()->reviewed_by)->toBe($staff->id);
    $this->actingAs($applicant, 'participant')->get($page)
        ->assertSeeText('Одобрено')->assertSeeText('Вернуться к игре');

    config()->set(['services.participant_notifications.vk.group_id' => '10', 'services.participant_notifications.vk.group_token' => 'example']);
    Http::preventStrayRequests();
    Http::fake([
        'api.vk.com/method/messages.isMessagesFromGroupAllowed' => Http::response(['response' => ['is_allowed' => 1]]),
        'api.vk.com/method/messages.send' => Http::response(['response' => 1]),
    ]);
    $this->artisan('clients:deliver')->assertSuccessful();
    $this->artisan('clients:deliver')->assertSuccessful();
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages.send')
        && $request['peer_id'] === '100' && str_contains($request['message'], 'одобрен'));
});

it('routes membership decisions to the captain and allows a member to leave or receive a staff transfer', function () {
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'owner', 'name' => 'Капитан']);
    $member = Participant::create(['provider' => 'vk', 'provider_subject' => 'member', 'name' => 'Участник']);
    $team = $captain->teams()->create(['current_name' => 'Лисы']);
    $second = $captain->teams()->create(['current_name' => 'Совы']);
    $page = route('play.account', ['section' => 'teams']);
    $this->actingAs($member, 'participant')->post(route('play.teams.store'), ['name' => 'лисы'])->assertRedirect($page);
    $this->get($page)->assertSeeText('Присоединиться к команде')->assertDontSeeText('Это моя команда');
    $this->post(route('play.team-access.store'), ['kind' => 'join', 'team_id' => $team->id, 'name' => 'лисы'])->assertRedirect($page);
    $this->post(route('play.team-access.store'), ['kind' => 'join', 'team_id' => $second->id, 'name' => 'совы'])->assertRedirect($page);
    $this->post(route('play.team-access.store'), ['kind' => 'join', 'team_id' => $team->id, 'name' => 'лисы'])->assertRedirect($page);
    expect($captain->clientMessages()->where('kind', 'team_access')->count())->toBe(2);
    $first = TeamAccessRequest::query()->where('team_id', $team->id)->sole();
    $last = TeamAccessRequest::query()->where('team_id', $second->id)->sole();
    $this->post(route('play.team-access.review', $first), ['approve' => true])->assertNotFound();
    $this->actingAs($captain, 'participant')->get($page)->assertSeeText('Запросы на вступление');
    $this->post(route('play.team-access.review', $first), ['approve' => true])->assertRedirect($page);
    $this->post(route('play.team-access.review', $last), ['approve' => false])->assertRedirect($page);
    $this->actingAs($member, 'participant')->get($page)->assertSeeText('Выйти из команды')->assertSeeText('Отклонено');
    $this->post(route('play.team-access.store'), ['kind' => 'join', 'team_id' => $second->id, 'name' => 'совы'])->assertRedirect($page);
    $retry = TeamAccessRequest::query()->pending()->sole();
    $this->actingAs($captain, 'participant')->post(route('play.team-access.review', $retry), ['approve' => true])->assertRedirect($page);
    expect(Team::query()->availableTo($member)->count())->toBe(2);
    $this->actingAs($member, 'participant')->delete(route('play.teams.members.remove', $second), ['member_id' => $member->id])->assertRedirect($page);
    expect($second->hasParticipant($member))->toBeFalse();

    $staff = User::factory()->create();
    Livewire::actingAs($staff, 'web')->test(TeamsCrud::class)->call('edit', $team->id)
        ->set('newCaptain', $member->id)->call('transferCaptain')->assertSee('Капитан команды изменён.');
    expect($team->fresh()->captain_participant_id)->toBe($member->id)
        ->and($team->members()->exists())->toBeFalse()
        ->and($team->fresh()->hasParticipant($captain))->toBeFalse();

    $this->actingAs($captain, 'participant')->post(route('play.team-access.store'), [
        'kind' => 'join', 'team_id' => $team->id, 'name' => 'лисы',
    ])->assertRedirect($page);
    $replacement = TeamAccessRequest::query()->pending()->sole();
    Livewire::actingAs($staff, 'web')->test(TeamsCrud::class)->call('edit', $team->id)
        ->assertSee('запрос на вступление')->set('newCaptain', $captain->id)->call('transferCaptain')
        ->assertSee('Капитан команды изменён.');
    expect($team->fresh()->captain_participant_id)->toBe($captain->id)
        ->and($replacement->fresh()->decision)->toBe(TeamAccessRequest::APPROVED);
});

it('finds teams by normalized name, keeps the game destination and refreshes changed claim actions', function () {
    $this->travelTo(Carbon::parse('2026-12-09 03:50:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'owner-search', 'phone' => '79011112233']);
    $member = Participant::create(['provider' => 'vk', 'provider_subject' => 'member-search']);
    $team = $captain->teams()->create(['current_name' => 'Белые лисы']);
    $legacy = DB::table('teams')->insertGetId(['current_name' => 'белые лисы']);
    DB::table('teams')->insert(['current_name' => 'БЕЛЫЕ ЛИСЫ', 'archived_at' => now()]);
    $legacyOwner = Participant::create(['provider' => 'vk', 'provider_subject' => 'legacy-captain']);
    $search = route('play.account', ['section' => 'teams', 'game' => $game->id, 'team_name' => 'БЕЛЫЕ  ЛИСЫ']);

    $this->get($search)->assertRedirect(route('play.login'));
    $this->actingAs($member, 'participant')->get($search)->assertOk()
        ->assertSeeText('Запросить вступление')->assertSeeText('Это моя команда')
        ->assertSeeText('Команда №'.$legacy)->assertDontSeeText('БЕЛЫЕ ЛИСЫ')->assertDontSeeText('79011112233');
    Team::findOrFail($legacy)->forceFill(['captain_participant_id' => $legacyOwner->id])->save();
    $claim = ['name' => 'белые лисы', 'game_id' => $game->id, 'kind' => 'claim',
        'explanation' => 'Играли в декабре.', 'team_id' => $legacy, 'from_search' => 1];
    $this->followingRedirects()->post(route('play.team-access.store'), $claim)->assertOk()
        ->assertSeeText('Доступ к команде изменился')->assertDontSeeText('Это моя команда');
    $join = array_replace($claim, ['kind' => 'join', 'team_id' => $team->id]);
    $this->followingRedirects()->post(route('play.team-access.store'), $join)->assertOk()->assertSeeText('На рассмотрении с');
    $this->post(route('play.team-access.store'), $join)->assertRedirect();
    $entry = TeamAccessRequest::query()->sole();
    expect($entry->team_id)->toBe($team->id)->and($entry->game_id)->toBe($game->id);
    $this->actingAs($captain, 'participant')->post(route('play.team-access.review', $entry), ['approve' => true])->assertRedirect();
    $this->actingAs($member, 'participant')->get($search)->assertSeeText('Открыть мою команду · Участник')
        ->assertSee(route('games.show', ['game' => $game, 'team' => $team->id]));
});

it('links same-name accounts to a manual card and unlinks by account without altering the team roster', function () {
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'roster-1', 'name' => 'Саша']);
    $member = Participant::create(['provider' => 'vk', 'provider_subject' => 'roster-2', 'name' => 'Саша']);
    $team = $captain->teams()->create(['current_name' => 'Состав']);
    $team->members()->attach($member);
    $player = Player::create(['name' => 'Саша']);
    $other = Player::create(['name' => 'Другая карточка']);
    $staff = User::factory()->create();

    $this->actingAs($staff, 'web')->get(route('admin.teams', ['team' => $team->id]))
        ->assertSeeText('Состав команды')->assertSeeText('Саша · Капитан · Telegram')
        ->assertSeeText('Саша · Участник · ВКонтакте')->assertSee(route('admin.client-chat', ['contact' => $member->id]));
    Livewire::actingAs($staff, 'web')->test(PlayersCrud::class)->call('edit', $player->id)
        ->set('participantSearch', 'Саша')->assertSeeText('Саша · Telegram')->assertSeeText('Саша · ВКонтакте')
        ->call('linkParticipant', $captain->id)->call('linkParticipant', $member->id)->assertHasNoErrors();
    expect($player->participants()->count())->toBe(2);
    Livewire::test(PlayersCrud::class)->call('edit', $other->id)
        ->call('linkParticipant', $member->id)->assertHasErrors('participantLink')
        ->call('unlinkParticipant', $member->id);
    expect($member->fresh()->player_id)->toBe($player->id);
    Livewire::test(PlayersCrud::class)->call('edit', $player->id)->call('unlinkParticipant', $member->id)->assertHasNoErrors();
    expect($member->fresh()->player_id)->toBeNull()->and($team->fresh()->hasParticipant($member))->toBeTrue();
});

it('keeps the registration contact when the current captain and their phone change', function () {
    $this->travelTo(Carbon::parse('2026-12-09 03:50:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'contact-captain', 'name' => 'Капитан', 'phone' => '79019990001']);
    $author = Participant::create(['provider' => 'vk', 'provider_subject' => 'contact-author', 'name' => 'Автор заявки']);
    confirmRegistrationChat($author);
    $team = $captain->teams()->create(['current_name' => 'Команда для записи']);
    $team->members()->attach($author);
    $this->actingAs($author, 'participant')->post(route('games.registrations.store', $game), captainForm($author, ['team_id' => $team->id]))->assertRedirect();
    $registration = GameRegistration::query()->sole();
    $staff = User::factory()->create();
    $captain->update(['phone' => '79019990003']);
    Livewire::actingAs($staff, 'web')->test(GameShow::class, ['game' => $game])
        ->assertSeeText('Контакт при записи')->assertSeeText($registration->captain_name)
        ->assertSeeText('Текущий капитан команды')->assertSeeText('+79019990003');
    $author->update(['phone' => '79019990002']);
    Livewire::test(TeamsCrud::class)->call('edit', $team->id)->set('newCaptain', $author->id)->call('transferCaptain');
    Livewire::test(GameShow::class, ['game' => $game])->assertSeeText($registration->captain_name)
        ->assertSeeText('+79011234567')->assertSeeText('+79019990002')->assertDontSeeText('+79019990003');
    expect($registration->fresh()->captain_phone)->toBe($registration->captain_phone);
});

it('permits a member to register once, lets the captain manage the entry and notifies only the applicant and captain', function () {
    $this->travelTo(Carbon::parse('2026-12-09 03:50:00', 'UTC'));
    $game = registrationGame();
    $people = collect(['101', '102', '103', '104'])->map(fn ($id) => Participant::create([
        'provider' => 'telegram', 'provider_subject' => $id, 'messenger_id' => $id, 'name' => 'Игрок '.$id,
    ]));
    [$captain, $author, $member, $removed] = $people->all();
    $people->each(fn (Participant $person) => confirmRegistrationChat($person));
    $team = $captain->teams()->create(['current_name' => 'Орбита']);
    $team->members()->attach([$author->id, $member->id, $removed->id]);
    $otherTeam = $author->teams()->create(['current_name' => 'Галактика']);
    $url = route('games.show', $game);
    $this->actingAs($author, 'participant')->post(route('games.registrations.store', $game), captainForm($author, ['team_id' => $team->id]))->assertRedirect($url);
    $this->post(route('games.registrations.store', $game), captainForm($author, ['team_id' => $otherTeam->id]))->assertRedirect($url);
    $registration = GameRegistration::query()->sole();
    $change = ['registration_id' => $registration->id, 'action' => 'players', 'players_count' => 9];
    $this->actingAs($member, 'participant')->get($url)->assertSeeText('Команда записана')->assertDontSeeText('Сохранить комментарий');
    $this->patch(route('games.registrations.update', $game), $change)->assertNotFound();
    $this->from($url)->post(route('games.registrations.store', $game), captainForm($member, ['team_id' => $team->id]))
        ->assertSessionHasErrors(['team_id' => 'Эта команда уже записана на игру.']);
    $this->actingAs($captain, 'participant')->delete(route('play.teams.members.remove', $team), ['member_id' => $removed->id])->assertRedirect();
    $this->patch(route('games.registrations.update', $game), $change)->assertRedirect($url);
    expect($registration->fresh()->players_count)->toBe(9);

    config()->set([
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
    ]);
    Http::preventStrayRequests();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(2);
    $this->travelTo(Carbon::parse('2026-12-09 11:01:00', 'UTC'));
    $this->artisan('registrations:deliver')->assertSuccessful();
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSentCount(4);
    foreach ([$captain, $author] as $recipient) {
        expect(RegistrationDelivery::query()->where('recipient_id', $recipient->id)->where('status', 'sent')->count())->toBe(2);
    }

    $this->actingAs($author, 'participant')->delete(route('play.teams.members.remove', $team), ['member_id' => $author->id])->assertRedirect();
    $this->patch(route('games.registrations.update', $game), $change)->assertNotFound();
    expect($registration->fresh()->cancelled_at)->toBeNull();
    $this->actingAs($captain, 'participant')->patch(route('games.registrations.update', $game), [
        'action' => 'cancel', 'registration_id' => $registration->id,
    ])->assertRedirect($url);
    expect($registration->fresh()->cancelled_at)->not->toBeNull();
});
