<?php

use App\Livewire\Admin\CurrentRegistration;
use App\Livewire\Admin\TeamsCrud;
use App\Models\GameParticipation;
use App\Models\GameRegistration;
use App\Models\MessageScenario;
use App\Models\Participant;
use App\Models\Team;
use App\Models\TeamDeletionRequest;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('blocks normalized duplicate names across captains, CRM and staff edits', function () {
    $captain = Participant::create(['provider' => 'vk', 'provider_subject' => 'team-owner']);
    $other = Participant::create(['provider' => 'telegram', 'provider_subject' => 'other-owner']);
    $crmTeam = Team::create(['current_name' => 'Полярная звезда']);
    $teamsPage = route('play.account', ['section' => 'teams']);
    $taken = 'Это название команды уже занято.';

    $this->actingAs($captain, 'participant')->from($teamsPage);
    $this->post(route('play.teams.store'), ['name' => "  Полярная\u{00a0} звезда  "])
        ->assertRedirect($teamsPage)->assertSessionHasErrors(['name' => $taken]);
    $this->post(route('play.teams.store'), ['name' => 'Новое созвездие'])->assertRedirect($teamsPage);
    $this->post(route('play.teams.store'), ['name' => 'НОВОЕ СОЗВЕЗДИЕ'])->assertSessionHasErrors(['name' => $taken]);
    expect($captain->teams()->sole()->current_name)->toBe('Новое созвездие');

    $this->actingAs($other, 'participant')->post(route('play.teams.store'), ['name' => "новое\u{00a0}созвездие"])
        ->assertRedirect($teamsPage)->assertSessionHasErrors(['name' => $taken]);
    expect($other->teams()->exists())->toBeFalse();

    $staff = User::factory()->create();
    Livewire::actingAs($staff, 'web')->test(TeamsCrud::class)->call('create')
        ->set('current_name', 'Новое созвездие')->call('save')->assertHasErrors('current_name');
    $second = $captain->teams()->create(['current_name' => 'Метеоры']);
    Livewire::test(TeamsCrud::class)->call('edit', $second->id)
        ->set('current_name', 'полярная звезда')->call('save')->assertHasErrors('current_name');
    expect($second->refresh()->current_name)->toBe('Метеоры');

    DB::table('teams')->insert(['current_name' => 'ПОЛЯРНАЯ ЗВЕЗДА']);
    $crmTeam->update(['current_name' => 'Утренняя звезда']);
    $this->actingAs($other, 'participant')->post(route('play.teams.store'), ['name' => 'Полярная звезда'])
        ->assertSessionHasErrors(['name' => $taken]);
});

it('allows only the active captain to rename a team and reopens the team form on validation errors', function () {
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'rename-owner']);
    $member = Participant::create(['provider' => 'telegram', 'provider_subject' => 'rename-member']);
    $team = $captain->teams()->create(['current_name' => 'Северное сияние']);
    $second = $captain->teams()->create(['current_name' => 'Утренняя звезда']);
    $team->members()->attach($member);
    $teamsPage = route('play.account', ['section' => 'teams']);
    $renameUrl = route('play.teams.rename', $team);
    $returnUrl = $teamsPage.'#my-team-'.$team->id;

    $this->patch($renameUrl, ['rename_name' => 'Полярная звезда'])->assertRedirect(route('play.login'));
    $this->actingAs($member, 'participant')->get($teamsPage)
        ->assertSeeText('Северное сияние')->assertDontSeeText('Переименовать');
    $this->patch($renameUrl, ['rename_name' => 'Полярная звезда'])->assertNotFound();

    $this->actingAs($captain, 'participant')->get($teamsPage)->assertSee($renameUrl)->assertSeeText('Переименовать');
    $this->patch($renameUrl, ['rename_name' => '  '])->assertRedirect($returnUrl)
        ->assertSessionHas('team_rename_error.message', 'Введите название команды.');
    $this->patch($renameUrl, ['rename_name' => 'УТРЕННЯЯ  ЗВЕЗДА'])
        ->assertRedirect($returnUrl)->assertSessionHas('team_rename_error.team', $team->id);
    $this->get($teamsPage)->assertSeeText('Это название команды уже занято.')
        ->assertSee('value="УТРЕННЯЯ  ЗВЕЗДА"', false)
        ->assertSee('value="'.$second->current_name.'"', false);
    expect($team->fresh()->current_name)->toBe('Северное сияние');

    $this->patch($renameUrl, ['rename_name' => "  полярная\u{00a0}  звезда  "])->assertRedirect($returnUrl)
        ->assertSessionHas('play_status', 'Название команды сохранено.');
    $this->patch($renameUrl, ['rename_name' => 'полярная звезда'])->assertRedirect($returnUrl)->assertSessionMissing('team_rename_error');
    expect($team->fresh()->current_name)->toBe('полярная звезда');

    $team->forceFill(['captain_participant_id' => $member->id])->save();
    $this->patch($renameUrl, ['rename_name' => 'Сияние'])->assertNotFound();
    $team->forceFill(['archived_at' => now()])->save();
    $this->actingAs($member, 'participant')->patch($renameUrl, ['rename_name' => 'Сияние'])->assertNotFound();
});

it('renames upcoming registrations for a team without changing its past registrations or delivery schedule', function () {
    $this->travelTo(Carbon::parse('2026-12-09 07:00:00', 'UTC'));
    config([
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
    ]);
    Http::fake(['api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])])->preventStrayRequests();
    MessageScenario::query()->where('default_key', MessageScenario::REMINDER)->update(['template' => 'Завтра играет {team}']);
    $upcoming = registrationGame();
    $past = $upcoming->replicate()->fill(['played_at' => '2026-12-08 19:00:00']);
    $past->save();
    $captain = confirmRegistrationChat(Participant::create(['provider' => 'telegram', 'provider_subject' => 'rename-registration-owner']));
    $member = confirmRegistrationChat(Participant::create(['provider' => 'telegram', 'provider_subject' => 'rename-registration-member']));
    $team = $captain->teams()->create(['current_name' => 'Северное сияние']);
    $team->members()->attach($member);
    $pastRegistration = $past->websiteRegistrations()->create([
        'team_id' => $team->id, 'team_name' => $team->current_name, 'participant_id' => $member->id,
        'players_count' => 5, 'captain_name' => 'Анна', 'captain_phone' => '79011234567',
    ]);

    $this->actingAs($member, 'participant')->post(route('games.registrations.store', $upcoming), captainForm(attributes: [
        'team_id' => $team->id, 'comment' => 'У окна',
    ]))->assertRedirect();
    $registration = $upcoming->websiteRegistrations()->sole();
    $queued = $registration->deliveries()->orderBy('id')->get()->toArray();
    $this->actingAs($captain, 'participant')->patch(route('play.teams.rename', $team), ['rename_name' => 'Млечный путь'])
        ->assertRedirect();
    Http::assertNothingSent();
    expect($registration->refresh()->team_name)->toBe('Млечный путь')
        ->and($registration->matchesReportedTeamName('Северное сияние'))->toBeTrue()
        ->and($registration->team_id)->toBe($team->id)
        ->and($registration->participant_id)->toBe($member->id)
        ->and($registration->players_count)->toBe(6)
        ->and($registration->comment)->toBe('У окна')
        ->and($registration->revision)->toBe(1)
        ->and($registration->deliveries()->orderBy('id')->get()->toArray())->toBe($queued)
        ->and($pastRegistration->fresh()->team_name)->toBe('Северное сияние');

    $this->actingAs($member, 'participant')->get(route('games.show', $upcoming))
        ->assertSeeText('Млечный путь')->assertDontSeeText('Северное сияние');
    $staff = User::factory()->create();
    Livewire::actingAs($staff, 'web')->test(CurrentRegistration::class)
        ->set('search', 'млечный путь')->call('toggleGame', $upcoming->id)->assertSee('Млечный путь');
    $this->get(route('admin.games.show', $upcoming))->assertOk()->assertSeeText('Млечный путь');

    $this->travelTo(Carbon::parse('2026-12-09 11:00:00', 'UTC'));
    $this->artisan('registrations:deliver')->assertSuccessful();
    Http::assertSent(fn (Request $request) => $request['text'] === 'Завтра играет Млечный путь');
});

it('queues an owned team once, lets staff decide, and preserves registrations and attendance on approval', function () {
    $this->travelTo(Carbon::parse('2026-12-10 08:00:00', 'UTC'));
    $game = registrationGame();
    $captain = Participant::create(['provider' => 'vk', 'provider_subject' => 'deletion-owner', 'name' => 'Анна']);
    confirmRegistrationChat($captain);
    $other = Participant::create(['provider' => 'vk', 'provider_subject' => 'another-captain']);
    $team = $captain->teams()->create(['current_name' => 'Малиновка']);
    $teamsPage = route('play.account', ['section' => 'teams']);
    $requestUrl = route('play.teams.request-deletion', $team);
    $form = captainForm(attributes: ['team_id' => $team->id]);
    $this->actingAs($captain, 'participant')->post(route('games.registrations.store', $game), $form)->assertRedirect();
    $registration = GameRegistration::query()->sole();
    $participation = $game->participations()->create([
        'team_id' => $team->id, 'team_name_at_time' => $team->current_name, 'players_count' => 6, 'revenue' => 1500,
    ]);

    $this->actingAs($other, 'participant')->post($requestUrl)->assertNotFound();
    $this->actingAs($captain, 'participant')->get($teamsPage)
        ->assertSeeText('Удалить команду «Малиновка»?')->assertSee(route('play.teams.request-deletion', $team));
    $this->post($requestUrl)->assertRedirect($teamsPage)->assertSessionHas('play_status');
    $this->post($requestUrl)->assertRedirect($teamsPage);
    $this->get($teamsPage)->assertSeeText('Ожидает подтверждения')->assertSeeText('Малиновка');
    $first = TeamDeletionRequest::query()->pending()->sole();
    expect($team->refresh()->archived_at)->toBeNull();
    $this->get(route('admin.teams'))->assertRedirect(route('login'));

    $staff = User::factory()->create();
    Livewire::actingAs($staff, 'web')->test(TeamsCrud::class)
        ->assertSee('Запросы на удаление команд')->assertSee('Малиновка')
        ->call('reviewDeletion', $first->id, false)->assertSee('Запрос на удаление отклонён.');
    $this->actingAs($captain, 'participant')->get($teamsPage)->assertSeeText('Администратор отклонил удаление.');
    $this->post($requestUrl)->assertRedirect($teamsPage);
    $second = TeamDeletionRequest::query()->pending()->sole();
    expect($second->id)->not->toBe($first->id);

    Livewire::actingAs($staff, 'web')->test(TeamsCrud::class)
        ->call('reviewDeletion', $first->id, true)->assertSee('Запрос уже рассмотрен.')
        ->call('reviewDeletion', $second->id, true)->assertSee('Удаление команды подтверждено.');
    expect($team->refresh()->archived_at)->not->toBeNull();
    expect($second->refresh()->reviewed_by)->toBe($staff->id);
    expect($registration->refresh()->team_id)->toBe($team->id);
    expect(GameParticipation::find($participation->id)?->team_id)->toBe($team->id);

    auth('web')->logout();
    $this->actingAs($captain, 'participant')->get($teamsPage)->assertDontSeeText('Малиновка');
    $future = $game->replicate();
    $future->save();
    $this->from(route('games.show', $future))->post(route('games.registrations.store', $future), $form)->assertSessionHasErrors('team_id');
    $this->post(route('play.teams.store'), ['name' => 'Малиновка'])->assertSessionHasErrors('name');
    expect($captain->teams()->active()->exists())->toBeFalse();
});
