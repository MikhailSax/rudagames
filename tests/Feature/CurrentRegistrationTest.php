<?php

use App\Livewire\Admin\CurrentRegistration;
use App\Livewire\Admin\GameShow;
use App\Models\Game;
use App\Models\GameRegistration;
use App\Models\Participant;
use App\Models\Product;
use App\Models\Team;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;

function openRegistrationGame(string $name, array $attributes = []): Game
{
    $product = Product::firstOrCreate(['name' => 'Музыкальный квиз']);
    $category = $product->categories()->firstOrCreate(['name' => 'Классика']);

    return Game::create($attributes + [
        'name' => $name,
        'product_id' => $product->id,
        'category_id' => $category->id,
        'played_at' => '2026-12-10 19:00:00',
    ]);
}

function currentWebsiteRegistration(Game $game, string $team, int $players, array $attributes = []): GameRegistration
{
    $participant = Participant::create(['provider' => 'vk', 'provider_subject' => (string) Str::uuid()]);

    $registration = $game->websiteRegistrations()->make([
        'participant_id' => $participant->id,
        'team_name' => $team,
        'players_count' => $players,
        'captain_name' => 'Анна с сайта',
        'captain_phone' => '89011234567',
    ]);
    $registration->forceFill($attributes + ['created_at' => '2026-12-08 02:00:00'])->save();

    return $registration;
}

beforeEach(function () {
    config(['games.registration_enabled' => true, 'games.timezone' => 'Asia/Irkutsk']);
    $this->travelTo(Carbon::parse('2026-12-10 10:59:00', 'UTC'));
});

test('only staff can access the registration tab and the default games page still lists all games', function () {
    $game = openRegistrationGame('Игра для проверки вкладок');
    currentWebsiteRegistration($game, 'Контакт только для сотрудника', 4);
    $tab = route('admin.games', ['tab' => 'registration']);

    $this->get($tab)->assertRedirect(route('login'))->assertDontSee('Контакт только для сотрудника');
    $participant = Participant::create(['provider' => 'vk', 'provider_subject' => 'no-staff-access']);
    $this->actingAs($participant, 'participant')->get($tab)->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create(), 'web')->get(route('admin.games'))
        ->assertOk()->assertSeeText('Добавить игру')->assertSeeText('Игра для проверки вкладок')
        ->assertSee($tab)->assertDontSeeText('Найти игру или команду');
    $this->get($tab.'&page=99')
        ->assertOk()->assertSeeText('Найти игру или команду')->assertSeeText('Игра для проверки вкладок')
        ->assertDontSeeText('Добавить игру')->assertDontSeeText('Контакт только для сотрудника')
        ->assertDontSee('89011234567');
});

test('the tab includes uncancelled games strictly before their local start in stable chronological order', function () {
    $nearest = openRegistrationGame('Первый выпуск', ['venue' => 'Старая площадка']);
    $sameTime = openRegistrationGame('Второй выпуск');
    $later = openRegistrationGame('Третий выпуск', ['played_at' => '2026-12-11 19:00:00']);
    openRegistrationGame('Уже началась', ['played_at' => '2026-12-10 18:59:00']);
    openRegistrationGame('Была вчера', ['played_at' => '2026-12-09 19:00:00']);
    openRegistrationGame('Отменённая игра', ['played_at' => '2026-12-12 19:00:00', 'cancelled_at' => now()]);

    $tab = Livewire::actingAs(User::factory()->create())->test(CurrentRegistration::class)
        ->assertSeeInOrder([$nearest->name, $sameTime->name, $later->name])
        ->assertSee('Старая площадка')->assertSee('Площадка не указана')
        ->assertSee('Заявлено игроков — 0')->assertDontSee('Уже началась')
        ->assertDontSee('Была вчера')->assertDontSee('Отменённая игра')
        ->call('toggleGame', $nearest->id)->assertSee('На эту игру пока никто не зарегистрировался')
        ->call('toggleGame', $sameTime->id)->assertSet('expandedGameIds', [$nearest->id, $sameTime->id])
        ->call('toggleGame', $later->id)
        ->call('toggleGame', $sameTime->id)->assertSet('expandedGameIds', [$nearest->id, $later->id]);

    $this->travelTo(Carbon::parse('2026-12-10 11:00:00', 'UTC'));
    $tab->call('$refresh')->assertDontSee($nearest->name)->assertDontSee($sameTime->name)
        ->assertSee($later->name)->assertSet('expandedGameIds', [$later->id]);
    $this->get(route('admin.games.show', $nearest))->assertOk();
});

test('both sources supply a chronological roster and only active website applications supply player totals', function () {
    $venue = Venue::create(['name' => 'Новая площадка', 'address' => 'Ленина, 10']);
    $game = openRegistrationGame('Смешанная регистрация', ['venue_id' => $venue->id, 'venue' => 'Старый адрес']);
    $registration = currentWebsiteRegistration($game, 'Команда с двумя заявками', 4, ['registered_at' => '2026-12-08 04:00:00']);
    currentWebsiteRegistration($game, 'Команда сайта', 6, ['captain_name' => 'Борис с сайта', 'captain_phone' => '123']);
    currentWebsiteRegistration($game, 'Отменённая команда', 8, ['cancelled_at' => now()]);
    $ruda = $game->rudaRegistrations()->make([
        'play_application_id' => 100,
        'ruda_event_day_id' => 'mixed',
        'team_name' => $registration->team_name,
        'captain_phone' => '123',
        'registrant_name' => 'Виктор из Руды',
        'registrant_phone' => '8 902 345-67-89',
    ]);
    $ruda->forceFill(['created_at' => '2026-12-08 03:00:00'])->save();
    $game->rudaRegistrations()->create(['play_application_id' => 101, 'ruda_event_day_id' => 'mixed']);
    $team = Team::create(['current_name' => 'Фактические участники']);
    $game->participations()->create(['team_id' => $team->id, 'team_name_at_time' => $team->current_name, 'players_count' => 25, 'revenue' => 0]);

    $tab = Livewire::actingAs(User::factory()->create())->test(CurrentRegistration::class)
        ->assertSee('Заявок — 4')->assertSee('Сайт — 2 · Руда — 2')
        ->assertSee('Игроков по заявкам сайта — 10')
        ->assertSee('Заявок Руды с неизвестной численностью — 2')
        ->assertSee($venue->name)->assertDontSee('Старый адрес')->assertDontSee('Виктор из Руды')
        ->call('toggleGame', $game->id)->assertSeeHtml('aria-expanded="true"')
        ->assertSee('08.12.2026 10:00')->assertSee('08.12.2026 11:00')->assertSee('08.12.2026 12:00')
        ->assertSee('Получено CRM')->assertSee('Не указано')->assertSee('Открыть карточку игры')
        ->assertSeeHtml('href="tel:+79023456789"')->assertSeeHtml('href="tel:+79011234567"')
        ->assertDontSee('tel:123')->assertDontSee('Фактические участники')->assertDontSee('Отменённая команда');
    expect(substr_count($tab->html(), 'Команда с двумя заявками'))->toBe(2);
    expect($tab->html())->toMatch('/Борис с сайта.*Виктор из Руды.*Анна с сайта.*Название не передано/su');
    expect($registration->team_id)->toBeNull();

    $details = Livewire::test(GameShow::class, ['game' => $game]);
    $details->call('editWebsiteRegistration', $registration->id)
        ->set('websiteRegistrationPlayers', '7')->call('saveWebsiteRegistration')->assertHasNoErrors();
    $tab->call('$refresh')->assertSee('Игроков по заявкам сайта — 13')->assertSet('expandedGameIds', [$game->id]);
    $details->call('setWebsiteRegistrationCancelled', $registration->id, true);
    $tab->call('$refresh')->assertSee('Заявок — 3')->assertSee('Игроков по заявкам сайта — 6')->assertDontSee('Анна с сайта');
    $details->call('setWebsiteRegistrationCancelled', $registration->id, false);
    $tab->call('$refresh')->assertSee('Заявок — 4')->assertSee('Игроков по заявкам сайта — 13')->assertSee('Анна с сайта');
    expect($game->participations()->count())->toBe(1);
});

test('search finds literal case-insensitive team and game names across pages and keeps the full roster', function () {
    $first = openRegistrationGame('Первое расписание');
    $unmatched = openRegistrationGame('Чужая игра');
    foreach (range(1, 19) as $number) {
        openRegistrationGame('Другой выпуск '.$number);
    }
    $last = openRegistrationGame('Последний квиз');
    currentWebsiteRegistration($first, 'ЁЛочка 100%', 4);
    currentWebsiteRegistration($first, 'Другая команда сайта', 6);
    currentWebsiteRegistration($unmatched, 'ёлочка 100%', 6, ['cancelled_at' => now()]);
    $last->rudaRegistrations()->create(['play_application_id' => 200, 'ruda_event_day_id' => 'last', 'team_name' => 'Студия ёЛОЧКА 100%']);

    Livewire::actingAs(User::factory()->create())->test(CurrentRegistration::class)
        ->assertDontSee($last->name)
        ->call('toggleGame', $first->id)
        ->set('search', '  ёлочка 100%  ')->assertSee($first->name)->assertSee($last->name)
        ->assertDontSee($unmatched->name)->assertSee('Заявок — 2')->assertSee('Другая команда сайта')
        ->assertSeeHtml('>ЁЛочка 100%</mark>')
        ->call('toggleGame', $last->id)->assertSee('Численность игроков неизвестна')->assertSeeHtml('>Студия ёЛОЧКА 100%</mark>')
        ->set('search', 'КВИЗ')->assertSee($last->name)->assertDontSee($first->name)
        ->set('search', '_')->assertSee('По запросу ничего не найдено')->assertSee('Сбросить поиск')
        ->call('clearSearch')->assertSet('search', '')->assertSee($first->name)->assertSee($unmatched->name);
});

test('empty, disabled and failed registration reads have different states and errors can be retried', function () {
    $tab = Livewire::actingAs(User::factory()->create())->test(CurrentRegistration::class)
        ->assertSee('Сейчас нет игр с открытой регистрацией');
    config(['games.registration_enabled' => false]);
    $tab->call('$refresh')->assertSee('Регистрация на сайте выключена')->assertSee('Все игры')
        ->assertDontSee('Сейчас нет игр с открытой регистрацией');

    config(['games.registration_enabled' => true]);
    $game = openRegistrationGame('Игра после восстановления');
    Schema::rename('ruda_registrations', 'unavailable_registrations');
    try {
        $tab->call('$refresh')->assertSee('Не удалось загрузить список регистраций')->assertSee('Повторить')
            ->assertDontSee('Сейчас нет игр с открытой регистрацией');
    } finally {
        Schema::rename('unavailable_registrations', 'ruda_registrations');
    }
    $tab->call('$refresh')->assertSee($game->name)->assertDontSee('Повторить');
});
