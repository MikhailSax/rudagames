<?php

use App\Livewire\Admin\BulkOutreach;
use App\Livewire\Admin\TeamSegmentation;
use App\Models\Campaign;
use App\Models\ClientMessage;
use App\Models\Game;
use App\Models\OutreachItem;
use App\Models\Participant;
use App\Models\Product;
use App\Models\Team;
use App\Models\TeamSegmentationRule;
use App\Models\User;
use App\Services\Reports\WeeklyReportService;
use App\Services\TeamSegmentation\Profiles;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function segmentationGame(string $playedAt): Game
{
    $product = Product::firstOrCreate(['name' => 'Сегментация']);

    return Game::create([
        'name' => 'Игра сегментации',
        'product_id' => $product->id,
        'category_id' => $product->categories()->firstOrCreate(['name' => 'Классика'])->id,
        'played_at' => $playedAt,
    ]);
}

function segmentationParticipation(Game $game, Team $team, int $players = 5, bool $confirmed = true)
{
    $row = $game->participations()->create([
        'team_id' => $team->id,
        'team_name_at_time' => $team->current_name,
        'players_count' => $players,
        'revenue' => 100,
    ]);
    if ($confirmed) {
        $row->forceFill(['report_confirmed_at' => now()])->save();
    }

    return $row;
}

it('counts unique completed games from the same verified history for every team', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 14:00:00', 'Asia/Irkutsk'));
    $staff = User::factory()->create();
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'segmentation']);
    $team = $captain->teams()->create(['current_name' => 'Команда с капитаном']);
    $legacy = Team::create(['current_name' => 'Историческая команда', 'ltv' => 1500]);
    $game = segmentationGame('2026-11-01 19:00:00');
    $source = Team::create(['current_name' => 'Команда из отчёта']);
    $registration = $game->websiteRegistrations()->create([
        'team_id' => $team->id, 'team_name' => $team->current_name, 'participant_id' => $captain->id,
        'captain_name' => 'Капитан', 'captain_phone' => '79000000000', 'players_count' => 5,
    ]);
    segmentationParticipation($game, $team);
    segmentationParticipation($game, $source)->forceFill(['website_registration_id' => $registration->id])->save();
    segmentationParticipation($game, $legacy, confirmed: false)->forceFill(['legacy_attendance_verified' => true])->save();
    segmentationParticipation(segmentationGame('2026-12-01 19:00:00'), $legacy, confirmed: false);
    segmentationParticipation(segmentationGame('2026-12-02 19:00:00'), $team, players: 0);
    segmentationParticipation(segmentationGame('2026-12-14 11:00:01'), $team);
    $cancelled = segmentationGame('2026-12-10 19:00:00');
    segmentationParticipation($cancelled, $team);
    $cancelled->update(['cancelled_at' => now()]);
    $deleted = segmentationGame('2026-12-11 19:00:00');
    segmentationParticipation($deleted, $team);
    $deleted->forceFill(['deleted_at' => now()])->save();

    app(Profiles::class)->apply(TeamSegmentationRule::current(), 0, $staff->id);

    foreach ([$team, $legacy] as $entry) {
        expect($entry->fresh()->games_count)->toBe(1)
            ->and($entry->fresh()->last_game_at->toDateTimeString())->toBe('2026-11-01 19:00:00')
            ->and($entry->fresh()->activity_status)->toBe('остывающая');
    }
    expect($legacy->fresh()->ltv)->toEqual(1500);
});

it('changes activity only after each 24-hour boundary and refreshes after committed registrations', function () {
    $start = CarbonImmutable::parse('2025-03-01 19:00:00', 'Asia/Irkutsk');
    $this->travelTo($start->addDays(30));
    $team = Team::create(['current_name' => 'Временные границы']);
    segmentationParticipation(segmentationGame($start->toDateTimeString()), $team);
    app(Profiles::class)->apply(TeamSegmentationRule::current(), 0, User::factory()->create()->id);

    foreach ([30 => ['активная', 'остывающая'], 90 => ['остывающая', 'спящая'], 365 => ['спящая', 'потерянная']] as $days => [$before, $after]) {
        foreach ([-1 => $before, 0 => $before, 1 => $after] as $offset => $status) {
            $this->travelTo($start->addDays($days)->addSeconds($offset));
            $this->artisan('teams:recalculate-profiles')->assertSuccessful();
            expect($team->fresh()->activity_status)->toBe($status);
        }
    }

    $upcoming = segmentationGame(now('Asia/Irkutsk')->addDay()->toDateTimeString());
    $external = DB::transaction(fn () => $upcoming->rudaRegistrations()->create([
        'team_id' => $team->id, 'play_application_id' => 88, 'ruda_event_day_id' => 'future',
    ]));
    expect($team->fresh()->activity_status)->toBe('активная')->and($team->fresh()->games_count)->toBe(1);
    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'future-registration']);
    $websiteGame = segmentationGame(now('Asia/Irkutsk')->addDays(2)->toDateTimeString());
    $website = DB::transaction(fn () => $websiteGame->websiteRegistrations()->create([
        'team_id' => $team->id, 'team_name' => $team->current_name, 'participant_id' => $captain->id,
        'captain_name' => 'Капитан', 'captain_phone' => '79000000000', 'players_count' => 5,
    ]));
    $external->update(['cancelled_at' => now()]);
    expect($team->fresh()->activity_status)->toBe('активная');
    $website->forceFill(['cancelled_at' => now()])->save();
    expect($team->fresh()->activity_status)->toBe('потерянная');
    $external->update(['cancelled_at' => null]);
    $upcoming->forceFill(['deleted_at' => now()])->save();
    expect($team->fresh()->activity_status)->toBe('потерянная');
});

it('previews without persisting, protects the settings and detects stale editors', function () {
    $team = Team::create(['current_name' => 'В предпросмотре']);
    $archived = Team::create(['current_name' => 'В архиве']);
    $archived->forceFill(['archived_at' => now()])->save();
    $this->get(route('admin.team-segmentation'))->assertRedirect(route('login'));
    $participant = Participant::create(['provider' => 'telegram', 'provider_subject' => 'no-staff-access']);
    $this->actingAs($participant, 'participant')->get(route('admin.team-segmentation'))->assertRedirect(route('login'));
    $staff = User::factory()->create();
    $this->actingAs($staff, 'web')->get(route('admin.team-segmentation'))
        ->assertOk()->assertSeeText('Сегментация команд');
    $editor = Livewire::actingAs($staff, 'web')->test(TeamSegmentation::class);
    $stale = Livewire::test(TeamSegmentation::class)->call('calculatePreview');

    $editor->set('thresholds.regular_games', 2)->call('calculatePreview')->assertHasErrors('thresholds.regular_games')
        ->set('thresholds.regular_games', 7)->call('save')->assertHasErrors('preview')
        ->call('calculatePreview')->assertSet('preview.changed', 1);
    expect($team->fresh()->lifecycle_stage)->toBeNull()->and(TeamSegmentationRule::current()->version)->toBe(0);

    $editor->call('save')->assertHasNoErrors()->assertSet('version', 1);
    expect($team->fresh()->lifecycle_stage)->toBe('новая')->and($archived->fresh()->lifecycle_stage)->toBe('новая');
    expect(TeamSegmentationRule::current()->regular_games)->toBe(7)
        ->and(TeamSegmentationRule::current()->changed_by)->toBe($staff->id);
    $stale->call('save')->assertHasErrors('version')->call('cancel')->assertSet('thresholds.regular_games', 7)
        ->call('restoreDefaults')->assertSet('thresholds.regular_games', 5);
});

it('previews a team list across several short attendance queries', function () {
    foreach (array_chunk(range(1, 205), 50) as $batch) {
        Team::query()->insert(array_map(fn (int $number) => ['current_name' => 'Команда '.$number], $batch));
    }

    $historyQueries = [];
    DB::listen(function ($query) use (&$historyQueries) {
        if (str_contains($query->sql, 'legacy_attendance_verified')) {
            $historyQueries[] = strlen($query->sql);
        }
    });

    $rules = TeamSegmentationRule::current();
    $preview = app(Profiles::class)->preview($rules, $rules->version);

    expect($preview['after']['lifecycle_stage']['новая'])->toBe(205)
        ->and($historyQueries)->toHaveCount(3)
        ->and(max($historyQueries))->toBeLessThanOrEqual(2000);
});

it('keeps game-count boundaries independent from activity and rolls back a failed publish', function () {
    $start = CarbonImmutable::parse('2026-04-04 19:00:00', 'Asia/Irkutsk');
    $this->travelTo($start->addDays(33));
    $games = collect(range(0, 14))->map(fn (int $offset) => segmentationGame($start->addDays($offset)->toDateTimeString()));
    $stages = [0 => 'новая', 1 => 'новая', 2 => 'развивающаяся', 4 => 'развивающаяся', 5 => 'постоянная',
        6 => 'постоянная', 7 => 'постоянная', 14 => 'постоянная', 15 => 'ядро сообщества'];
    $teams = [];
    foreach ($stages as $count => $stage) {
        $teams[$count] = Team::create(['current_name' => 'Стадия '.$count]);
        foreach ($games->take($count) as $game) {
            segmentationParticipation($game, $teams[$count]);
        }
    }

    $profiles = app(Profiles::class);
    $staffId = User::factory()->create()->id;
    $profiles->apply(TeamSegmentationRule::current(), 0, $staffId);
    foreach ($stages as $count => $stage) {
        expect($teams[$count]->fresh()->lifecycle_stage)->toBe($stage);
    }

    $proposed = TeamSegmentationRule::current()->fill(['regular_games' => 7]);
    $activity = $teams[6]->fresh()->activity_status;
    expect($profiles->preview($proposed, 1)['changed'])->toBe(2);
    Team::saving(function (Team $team) use ($teams) {
        if ($team->id === $teams[6]->id) {
            throw new RuntimeException('save failed');
        }
    });

    expect(fn () => $profiles->apply($proposed, 1, $staffId))->toThrow(RuntimeException::class, 'save failed');
    expect(TeamSegmentationRule::current()->regular_games)->toBe(5)->and($teams[5]->fresh()->lifecycle_stage)->toBe('постоянная');
    Team::flushEventListeners();

    expect($profiles->apply($proposed, 1, $staffId)['changed'])->toBe(2)
        ->and($teams[6]->fresh()->lifecycle_stage)->toBe('развивающаяся')
        ->and($teams[6]->fresh()->activity_status)->toBe($activity)
        ->and($teams[7]->fresh()->lifecycle_stage)->toBe('постоянная')
        ->and($profiles->apply($proposed, 2, $staffId)['changed'])->toBe(0);
});

it('uses the same attendance and configurable UTC thresholds in new weekly reports', function () {
    $first = CarbonImmutable::parse('2026-09-01 19:00:00', 'Asia/Irkutsk');
    $period = $first->addDays(10)->startOfDay();
    $this->travelTo($period->addDays(3));
    $opening = segmentationGame($first->toDateTimeString());
    $boundary = segmentationGame($first->addDays(10)->toDateTimeString());
    $after = segmentationGame($first->addDays(10)->addSecond()->toDateTimeString());
    foreach (['Ровно порог сна', 'После порога сна', 'Потеря в периоде'] as $name) {
        $team = Team::create(['current_name' => $name]);
        segmentationParticipation($opening, $team);
        match ($name) {
            'Ровно порог сна' => segmentationParticipation($boundary, $team),
            'После порога сна' => segmentationParticipation($after, $team),
            default => segmentationParticipation($after, $team, confirmed: false),
        };
    }
    $rules = TeamSegmentationRule::current()->fill(['cooling_days' => 5, 'dormant_days' => 10, 'lost_days' => 11]);
    app(Profiles::class)->apply($rules, 0, User::factory()->create()->id);
    $report = app(WeeklyReportService::class)->generateFor($period, $period->addDays(1));

    expect($report->returning_teams_count)->toBe(2)
        ->and($report->reactivated_teams_count)->toBe(1)
        ->and($report->lost_teams_count)->toBe(1);
});

it('rechecks a draft team audience while preserving scheduled recipients and the message queue', function () {
    config(['services.participant_oauth.telegram.client_id' => '123', 'services.participant_notifications.telegram.bot_token' => '123:test']);
    $staff = User::factory()->create();
    $captain = Participant::forceCreate([
        'provider' => 'telegram', 'provider_subject' => 'draft-captain', 'messenger_id' => '52',
        'name' => 'Капитан', 'marketing_consent_at' => now(), 'chat_allowed_at' => now(),
    ]);
    $team = $captain->teams()->create(['current_name' => 'Команда из черновика', 'lifecycle_stage' => 'постоянная']);
    $start = now('Asia/Irkutsk')->addHour()->format('Y-m-d\TH:i');
    $editor = fn () => Livewire::actingAs($staff, 'web')->test(BulkOutreach::class)
        ->call('createCampaign')->set('channel', 'telegram')->set('lifecycleFilter', 'постоянная')
        ->call('toggle', $team->id)->set('versions.common.0.doc.content.0.content', [['type' => 'text', 'text' => 'Здравствуйте!']])
        ->call('go', 3);

    $editor()->set('start', $start)->call('review')->call('confirmCampaign')->assertHasNoErrors();
    $scheduled = Campaign::where('status', 'scheduled')->sole();
    $recipients = OutreachItem::where('campaign_id', $scheduled->id)->get()->toArray();
    expect($recipients)->toHaveCount(1);
    $draft = $editor()->call('saveDraft')->assertSet('savedRecipientCount', 1);
    $queued = ClientMessage::count();

    app(Profiles::class)->apply(TeamSegmentationRule::current(), 0, $staff->id);

    $draft->call('openCampaign', Campaign::where('status', 'draft')->sole()->id)
        ->assertSee('После сохранения черновика число получателей изменилось с 1 до 0.');
    expect(OutreachItem::where('campaign_id', $scheduled->id)->get()->toArray())->toBe($recipients)
        ->and(ClientMessage::count())->toBe($queued);
});
