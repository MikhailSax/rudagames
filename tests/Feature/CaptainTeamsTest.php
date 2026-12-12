<?php

use App\Livewire\Admin\TeamsCrud;
use App\Models\GameParticipation;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\Team;
use App\Models\TeamDeletionRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
