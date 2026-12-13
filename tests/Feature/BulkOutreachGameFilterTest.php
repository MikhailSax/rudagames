<?php

use App\Livewire\Admin\BulkOutreach;
use App\Models\Game;
use App\Models\OutreachItem;
use App\Models\Participant;
use App\Models\Product;
use App\Models\Team;
use App\Models\User;
use Livewire\Livewire;

test('outreach combines selected games with team filters and queues one message per selected team', function () {
    config([
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
    ]);

    $captain = Participant::create(['provider' => 'telegram', 'provider_subject' => 'outreach-games', 'messenger_id' => '123']);
    $captain->forceFill(['notification_status' => Participant::ENABLED, 'marketing_consent_at' => now(), 'chat_allowed_at' => now()])->save();
    $product = Product::create(['name' => 'Квиз']);
    $category = $product->categories()->create(['name' => 'Тематическая']);
    $gameDetails = ['product_id' => $product->id, 'category_id' => $category->id];
    $first = Game::create($gameDetails + ['name' => 'Гарри Поттер', 'played_at' => '2025-11-02 19:00', 'venue' => 'Первая площадка']);
    $second = Game::create($gameDetails + ['name' => 'Гарри Поттер', 'played_at' => '2025-12-03 20:00', 'venue' => 'Вторая площадка']);
    $future = Game::create($gameDetails + ['name' => 'Гарри Поттер — будущая игра', 'played_at' => now()->addYear()]);
    Game::create($gameDetails + ['name' => 'Гарри Поттер — отменённая игра', 'played_at' => '2025-12-15 19:00', 'cancelled_at' => now()]);

    $sleeping = ['activity_status' => 'спящая'];
    $both = $captain->teams()->create($sleeping + ['current_name' => 'Команда обеих игр']);
    $onlyFirst = $captain->teams()->create($sleeping + ['current_name' => 'Команда первой игры']);
    $onlySecond = $captain->teams()->create(['current_name' => 'Команда второй игры', 'activity_status' => 'активная']);
    $absent = $captain->teams()->create($sleeping + ['current_name' => 'Неявившаяся команда']);
    $registered = $captain->teams()->create($sleeping + ['current_name' => 'Только заявка']);
    $first->websiteRegistrations()->create([
        'team_id' => $registered->id, 'participant_id' => $captain->id, 'team_name' => $registered->current_name,
        'captain_name' => 'Капитан', 'captain_phone' => '79001110009', 'players_count' => 4,
    ]);

    $attend = fn (Game $game, Team $team, int $players) => $game->participations()->create([
        'team_id' => $team->id, 'team_name_at_time' => $team->current_name, 'players_count' => $players,
    ]);
    $attend($first, $both, 4);
    $attend($second, $both, 5)->forceFill(['report_confirmed_at' => now()])->save();
    $attend($first, $onlyFirst, 3);
    $attend($second, $onlySecond, 4);
    $attend($first, $absent, 0);

    Livewire::actingAs(User::factory()->create())->test(BulkOutreach::class)->call('createCampaign')
        ->call('selectAll')
        ->set('gameSearch', 'гАрРи пОтТеР')
        ->assertSeeText('Первая площадка')->assertSeeText('Вторая площадка')
        ->assertDontSeeText('будущая игра')->assertDontSeeText('отменённая игра')
        ->call('toggleGame', $future->id)->assertSet('selectedGameIds', [])
        ->call('toggleGame', $first->id)->assertSet('selected', [])->assertSet('selectedGameIds', [$first->id])
        ->assertSeeText('Команда первой игры')->assertDontSeeText('Команда второй игры')
        ->call('toggleGame', $second->id)->assertSet('selectedGameIds', [$first->id, $second->id])
        ->assertSeeText('Команда второй игры')
        ->assertDontSeeText('Неявившаяся команда')->assertDontSeeText('Только заявка')
        ->call('selectAll')->assertSet('selected', [
            $both->id => $captain->id, $onlyFirst->id => $captain->id, $onlySecond->id => $captain->id,
        ])
        ->set('gameMatch', 'all')->assertSet('selected', [])
        ->assertSeeText('Команда обеих игр')
        ->assertDontSeeText('Команда первой игры')->assertDontSeeText('Команда второй игры')
        ->set('gameMatch', 'any')->set('activityFilter', 'спящая')
        ->assertSeeText('Команда первой игры')->assertDontSeeText('Команда второй игры')
        ->call('selectAll')->assertSet('selected', [$both->id => $captain->id, $onlyFirst->id => $captain->id])
        ->set('gameSearch', 'другая игра')->assertSeeText('Игры не найдены.')
        ->assertSeeHtml('aria-label="Убрать игру Гарри Поттер, 02.11.2025 19:00"')
        ->assertSet('selected', [$both->id => $captain->id, $onlyFirst->id => $captain->id])
        ->call('toggleGame', $first->id)->assertSet('selected', [])->assertSet('selectedGameIds', [$second->id])
        ->assertDontSeeText('Команда первой игры')
        ->call('toggleGame', $second->id)->assertSet('selectedGameIds', [])->assertSeeText('Только заявка')
        ->call('toggleGame', $first->id)->call('toggleGame', $second->id)
        ->set('gameMatch', 'all')->call('selectAll')
        ->set('channel', 'telegram')->set('versions.common.0.doc.content.0.content', [['type' => 'text', 'text' => 'Привет, {team}!']])
        ->call('go', 3)->call('review')->call('confirmCampaign')->assertHasNoErrors()->assertSet('step', 4);

    expect(OutreachItem::query()->pluck('team_id')->all())->toBe([$both->id]);
});
