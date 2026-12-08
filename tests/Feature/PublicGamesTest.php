<?php

use App\Livewire\Admin\GamesCrud;
use App\Models\Game;
use App\Models\GameCategory;
use App\Models\Product;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

test('the public schedule and staff filters share the Irkutsk start boundary', function () {
    $this->travelTo(Carbon::parse('2026-12-10 11:00:00', 'UTC'));

    $product = Product::create(['name' => 'Квиз']);
    $category = GameCategory::create(['product_id' => $product->id, 'name' => 'Классика']);
    $makeGame = fn (array $attributes) => Game::create($attributes + [
        'product_id' => $product->id,
        'category_id' => $category->id,
        'played_at' => '2026-12-10 19:01:00',
    ]);

    $past = $makeGame(['name' => 'Вчерашняя игра', 'played_at' => '2026-12-09 19:00:00']);
    $starting = $makeGame(['name' => 'Игра ровно сейчас', 'played_at' => '2026-12-10 19:00:00']);
    $midnight = $makeGame(['name' => 'Игра после полуночи', 'played_at' => '2026-12-11 00:30:00']);
    $cancelled = $makeGame(['name' => 'Отменённая игра', 'cancelled_at' => now()]);
    $venue = Venue::create(['name' => 'Бар на Набережной', 'address' => 'ул. Нижняя, 12']);
    $first = $makeGame([
        'name' => 'Первая игра', 'venue' => 'Старый бар', 'venue_id' => $venue->id, 'cost' => 550,
        'actual_revenue' => 76543.21, 'ruda_event_day_id' => 'hidden-event-day',
    ]);
    $second = $makeGame(['name' => 'Вторая игра', 'venue' => '  Текстовая площадка  ', 'cost' => 0]);

    $this->get(route('home'))->assertOk()
        ->assertSeeInOrder([$first->name, $second->name, $midnight->name])
        ->assertDontSeeText($past->name)
        ->assertDontSeeText($starting->name)
        ->assertDontSeeText($cancelled->name)
        ->assertSeeText('Бар на Набережной')
        ->assertSeeText('ул. Нижняя, 12')
        ->assertSeeText('Текстовая площадка')
        ->assertSeeText('Площадка уточняется')
        ->assertSeeText('550 ₽ с человека')
        ->assertSeeText('Стоимость уточняется')
        ->assertSeeText('Бесплатно')
        ->assertDontSee('hidden-event-day')
        ->assertDontSee('76543')
        ->assertDontSee($first->venue);

    $venue->update(['address' => 'Новый адрес']);
    $this->get(route('games.show', $first->id))->assertOk()->assertSeeText('Новый адрес')->assertDontSeeText('ул. Нижняя, 12');
    $this->get(route('games.show', $starting->id))->assertOk()->assertSeeText('Запись закрыта');
    $this->get(route('games.show', $cancelled->id))->assertOk()->assertSeeText('Игра отменена');
    $this->get(route('games.show', 999999))->assertNotFound();

    $this->travelTo(Carbon::parse('2026-12-10 16:00:00', 'UTC'));
    $this->get(route('home'))->assertSeeText($midnight->name)->assertDontSeeText($first->name);
    $this->travelTo(Carbon::parse('2026-12-10 16:30:00', 'UTC'));
    $this->get(route('home'))->assertDontSeeText($midnight->name);

    $this->travelTo(Carbon::parse('2026-12-10 11:00:00', 'UTC'));
    Livewire::actingAs(User::factory()->create())
        ->test(GamesCrud::class)
        ->set('timeFilter', 'upcoming')
        ->assertSee($first->name)
        ->assertDontSee($starting->name)
        ->set('timeFilter', 'past')
        ->assertSee($starting->name)
        ->assertDontSee($first->name);
});
