<?php

use App\Livewire\Admin\GamesCrud;
use App\Livewire\Admin\VenuesCrud;
use App\Models\Game;
use App\Models\GameCategory;
use App\Models\Product;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

test('staff can manage venues and must select one when creating a game', function () {
    $this->get(route('admin.venues'))->assertRedirect(route('login'));
    $user = User::factory()->create();

    $venueForm = Livewire::actingAs($user)->test(VenuesCrud::class)
        ->call('openForm')
        ->set('name', '  Бар «Рудник»  ')
        ->call('save')
        ->assertHasNoErrors();

    $venue = Venue::sole();
    expect($venue->name)->toBe('Бар «Рудник»')->and($venue->address)->toBeNull();

    $venueForm->call('openForm', $venue->id)
        ->set('address', ' ул. Ленина, 1 ')
        ->call('save')
        ->assertHasNoErrors();

    $product = Product::create(['name' => 'Квиз']);
    $category = GameCategory::create(['product_id' => $product->id, 'name' => 'Классика']);

    Livewire::actingAs($user)->test(GamesCrud::class)
        ->call('create')
        ->set('name', 'Вечер игры')
        ->set('product_id', $product->id)
        ->set('category_id', $category->id)
        ->set('played_at', '2026-12-11T19:00')
        ->call('save')
        ->assertHasErrors(['venue_id' => 'required'])
        ->set('venue_id', $venue->id)
        ->call('save')
        ->assertHasNoErrors();

    $game = Game::sole();
    expect($game->venue_id)->toBe($venue->id)
        ->and($game->venue)->toBe($venue->name)
        ->and($game->venueRecord->address)->toBe('ул. Ленина, 1');

    $venueForm->call('delete', $venue->id)
        ->assertHasErrors('delete')
        ->assertSee('Площадку нельзя удалить, пока к ней привязаны игры.');
    expect(fn () => $venue->delete())->toThrow(QueryException::class);

    $game->delete();
    $venueForm->call('delete', $venue->id)->assertHasNoErrors();
    $this->assertDatabaseMissing('venues', ['id' => $venue->id]);
});
