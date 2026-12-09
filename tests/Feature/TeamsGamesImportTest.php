<?php

use App\Livewire\Admin\DataImport;
use App\Models\ClientMessage;
use App\Models\Game;
use App\Models\GameParticipation;
use App\Models\Participant;
use App\Models\Team;
use App\Models\User;
use App\Services\ClientCommunications\AttendanceReport;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function importBook(array $rows, ?array $headers = null): UploadedFile
{
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([
        $headers ?? ['Команда', 'Телефон', 'Продукт', 'Категория', 'Пакет', 'Дата игры', 'Игроков сыграло', 'Выручка за команду'],
        ...$rows,
    ], null, 'A1', true);
    $file = UploadedFile::fake()->create('games.xlsx');
    (new Xlsx($book))->save($file->getRealPath());
    $book->disconnectWorksheets();

    return $file;
}

function importEntry(int $players, int $revenue, mixed $date = '03.01.2027 19:00', string $name = 'Игра для импорта', string $phone = '79011112233'): array
{
    return ['Тестовая команда', $phone, 'Квиз для импорта', 'Классика', $name, $date, $players, $revenue];
}

test('web preview and console validate real Excel dates before any related writes', function () {
    $serial = Date::dateTimeToExcel(new DateTimeImmutable('2027-01-03 19:30:45'));
    $file = importBook([
        importEntry(4, 1000, $serial),
        importEntry(8, 2000, '2027-01-03T19:00'),
        importEntry(2, 10, '31.02.2027 19:00', 'Невозможная дата', '79010000001'),
        importEntry(2, 10, null, 'Пустая дата', '79010000002'),
        importEntry(2, 10, 'неизвестно', 'Некорректная дата', '79010000003'),
        importEntry(2, 10, '03.01.2027', 'Без времени', '79010000004'),
        importEntry(2, 10, '01/02/2027 19:00', 'Неоднозначная дата', '79010000005'),
    ]);
    $staff = User::factory()->create();
    $component = Livewire::actingAs($staff)->test(DataImport::class)->set('file', $file)->call('preview')
        ->assertHasNoErrors()->assertSeeText('Предпросмотр импорта')
        ->assertSeeText('2027-01-03 19:30:45')->assertSeeText('Дата игры · «31.02.2027 19:00»')
        ->assertSeeText('Дата игры · (пусто)')->assertSeeText('Дата игры · «неизвестно»');
    expect(Game::count())->toBe(0)->and(Team::count())->toBe(0);

    $component->call('selectNew')->assertSeeText('Применить выбранные (2)')->call('apply')
        ->assertSeeText('Результаты импорта')->assertHasNoErrors();
    expect(Game::orderBy('played_at')->get()->map(fn (Game $game) => $game->played_at->toDateTimeString())->all())
        ->toBe(['2027-01-03 19:00:00', '2027-01-03 19:30:45']);
    expect(Team::count())->toBe(1)->and(GameParticipation::count())->toBe(2);
    $batch = $component->get('batch');
    $component->call('apply')->assertSeeText('Результаты импорта');
    $this->get(route('admin.import', ['batch' => $batch]))->assertSeeText('Результаты импорта');
    Livewire::actingAs(User::factory()->create())->withQueryParams(['batch' => $batch])->test(DataImport::class)
        ->assertDontSeeText('Результаты импорта');

    $this->artisan('import:teams-games', ['file' => $file->getRealPath()])
        ->expectsOutputToContain('неизвестно')->assertFailed();
    expect(GameParticipation::count())->toBe(2);

    $missing = importBook([['Тестовая команда']], ['Команда']);
    $this->artisan('import:teams-games', ['file' => $missing->getRealPath()])
        ->expectsOutputToContain('Нет обязательных колонок')->assertFailed();
    expect(GameParticipation::count())->toBe(2);
});

test('staff choose Excel changes and separately confirm attendance without overwriting newer edits', function () {
    $start = '03.01.2025 19:00';
    $initial = importBook([importEntry(4, 1000, $start)]);
    $changed = importBook([importEntry(8, 2000, $start), importEntry(2, 300, '03.01.2025 20:00', 'Новая игра')]);
    $this->artisan('import:teams-games', ['file' => $initial->getRealPath()])->assertSuccessful();
    $this->artisan('import:teams-games', ['file' => $initial->getRealPath()])->assertSuccessful();
    $this->artisan('import:teams-games', ['file' => $changed->getRealPath()])
        ->expectsOutputToContain('4 → 8 игроков')->assertSuccessful();
    $row = GameParticipation::where('players_count', 4)->sole();
    $game = $row->game;
    app(AttendanceReport::class)->confirm($game, [$row->id]);
    $sent = Participant::create(['provider' => 'vk', 'provider_subject' => '1500']);
    ClientMessage::create([
        'participant_id' => $sent->id, 'game_id' => $game->id, 'team_id' => $row->team_id,
        'participation_id' => $row->id, 'kind' => 'after_game', 'event_key' => 'excel-before-change',
        'body' => 'Уже отправлено', 'occurred_at' => now(), 'status' => 'sent',
    ]);

    $staff = User::factory()->create();
    $review = fn (User $staff, UploadedFile $file) => Livewire::actingAs($staff)->test(DataImport::class)
        ->set('file', UploadedFile::fake()->createWithContent('games.xlsx', file_get_contents($file->getRealPath())))
        ->call('preview')->assertHasNoErrors();
    $review($staff, $changed)->assertSeeText('4 → 8 игроков')->set('selected.2', true)->call('apply')
        ->assertSeeText('Отдельно подтвердите изменение явки');
    expect($row->fresh()->players_count)->toBe(4);
    $first = $review($staff, $changed);
    $otherStaff = User::factory()->create();
    $stale = $review($otherStaff, importBook([importEntry(6, 1700, $start)]));
    Livewire::actingAs($staff);
    $first->set('selected.2', true)->set('confirmed.2', true)->call('apply')->assertHasNoErrors();
    expect($row->fresh()->players_count)->toBe(8)->and($game->fresh()->actual_revenue)->toBe('2000.00');
    $first->call('apply')->assertHasNoErrors();
    Livewire::actingAs($otherStaff);
    $stale->set('selected.2', true)->set('confirmed.2', true)->call('apply')
        ->assertSeeText('Данные изменились после предпросмотра')->assertSeeText('8 чел., 2000.00 ₽');
    expect($row->fresh()->players_count)->toBe(8)->and($game->fresh()->actual_revenue)->toBe('2000.00');

    $none = $review($staff, importBook([importEntry(0, 0, $start), importEntry(3, 10, '03.01.2025 21:00', 'Не выбрана')]));
    $none->set('selected.2', true)->set('confirmed.2', true)->call('apply')->assertSeeText('Не выбрано');
    expect($row->fresh()->players_count)->toBe(0)->and($row->fresh()->report_confirmed_at)->not->toBeNull()
        ->and($game->fresh()->actual_revenue)->toBe('0.00');
    $this->assertDatabaseHas('client_messages', ['event_key' => 'excel-before-change', 'status' => 'sent']);
    $this->assertDatabaseMissing('games', ['name' => 'Не выбрана']);
});

test('different rows for the same game and team cannot be applied', function () {
    $file = importBook([importEntry(4, 1000), importEntry(8, 2000)]);
    $this->artisan('import:teams-games', ['file' => $file->getRealPath()])
        ->expectsOutputToContain('Несколько строк с разными результатами')->assertFailed();
    expect(Game::count())->toBe(0)->and(Team::count())->toBe(0);
});
