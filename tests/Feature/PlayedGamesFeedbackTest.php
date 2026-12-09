<?php

use App\Livewire\Admin\FeedbackIndicator;
use App\Livewire\Admin\GameShow;
use App\Models\ClientMessage;
use App\Models\Game;
use App\Models\GameFeedback;
use App\Models\GameParticipation;
use App\Models\MessageScenario;
use App\Models\Participant;
use App\Models\Product;
use App\Models\Team;
use App\Models\TeamAccessRequest;
use App\Models\User;
use App\Services\ClientCommunications\AttendanceReport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function feedbackGame(Team $team, string $name, string $playedAt, int $players = 6): GameParticipation
{
    $product = Product::create(['name' => 'Квиз '.$name]);
    $game = Game::create([
        'name' => $name, 'played_at' => $playedAt, 'product_id' => $product->id,
        'category_id' => $product->categories()->create(['name' => 'Классика'])->id,
    ]);

    return $game->participations()->create([
        'team_id' => $team->id, 'team_name_at_time' => $team->current_name, 'players_count' => $players,
    ])->setRelation('game', $game);
}

function feedbackPlayer(string $id, bool $enabled = true): Participant
{
    $player = Participant::create(['provider' => 'telegram', 'provider_subject' => $id, 'messenger_id' => $id, 'name' => 'Игрок '.$id]);
    $player->forceFill([
        'notification_status' => $enabled ? Participant::ENABLED : Participant::DISABLED,
        'chat_allowed_at' => now(),
    ])->save();

    return $player;
}

function joinForFeedback(Participant $captain, Participant $member, Team $team): void
{
    test()->actingAs($member, 'participant')->post(route('play.team-access.store'), [
        'kind' => 'join', 'team_id' => $team->id, 'name' => $team->current_name,
    ])->assertRedirect();
    $request = TeamAccessRequest::query()->pending()->whereBelongsTo($member, 'participant')->sole();
    test()->actingAs($captain, 'participant')->post(route('play.team-access.review', $request), ['approve' => true])->assertRedirect();
}

beforeEach(function () {
    config()->set([
        'games.feedback_starts_at' => '2027-01-02 00:00:00',
        'services.participant_oauth.telegram.client_id' => '123456',
        'services.participant_notifications.telegram.bot_token' => '123456:example',
    ]);
    $this->travelTo(Carbon::parse('2027-01-01 09:00:00', 'Asia/Irkutsk'));
    Http::preventStrayRequests();
});

it('includes the first second of the launch date and excludes cancelled games', function () {
    $captain = feedbackPlayer('101');
    $this->actingAs($captain, 'participant')->post(route('play.teams.store'), ['name' => 'Компас']);
    $team = $captain->teams()->sole();
    $older = feedbackGame($team, 'Секунда до запуска', '2027-01-01 23:59:59');
    $first = feedbackGame($team, 'Ровно в момент запуска', '2027-01-02 00:00:00');
    $later = feedbackGame($team, 'Секунда после запуска', '2027-01-02 00:00:01');
    $cancelled = feedbackGame($team, 'Отменённая игра', '2027-01-02 00:00:02');
    $this->travelTo(Carbon::parse('2027-01-02 10:00:00', 'Asia/Irkutsk'));
    foreach ([$older, $first, $later, $cancelled] as $entry) {
        app(AttendanceReport::class)->confirm($entry->game, [$entry->id]);
    }
    $cancelled->game->update(['cancelled_at' => now()]);

    $history = route('play.account', ['section' => 'played']);
    $this->get($history)->assertOk()->assertSeeText($first->game->name)->assertSeeText($later->game->name)
        ->assertDontSeeText($older->game->name)->assertDontSeeText($cancelled->game->name);
    config()->set('games.feedback_starts_at', null);
    $this->get($history)->assertOk()->assertDontSeeText($first->game->name)->assertDontSeeText($later->game->name);
});

it('keeps confirmed games from membership periods after leaving and excludes games outside those periods', function () {
    $captain = feedbackPlayer('101');
    $member = feedbackPlayer('102');
    $this->actingAs($captain, 'participant')->post(route('play.teams.store'), ['name' => 'Компас'])->assertRedirect();
    $team = $captain->teams()->sole();
    $this->travelTo(Carbon::parse('2027-01-03 09:00:00', 'Asia/Irkutsk'));
    joinForFeedback($captain, $member, $team);
    $old = feedbackGame($team, 'Старая игра', '2027-01-01 19:00:00');
    $beforeJoin = feedbackGame($team, 'До вступления', '2027-01-02 19:00:00');
    $played = feedbackGame($team, 'В период членства', '2027-01-03 19:00:00');
    $notAttended = feedbackGame($team, 'Неявка команды', '2027-01-03 20:00:00', 0);
    $noReport = feedbackGame($team, 'Нет отчёта', '2027-01-03 21:00:00');
    $gap = feedbackGame($team, 'В перерыве', '2027-01-05 19:00:00');
    $afterRejoin = feedbackGame($team, 'После возвращения', '2027-01-06 19:00:00');
    $this->travelTo(Carbon::parse('2027-01-04 09:00:00', 'Asia/Irkutsk'));
    $this->actingAs($member, 'participant')->delete(route('play.teams.members.remove', $team), ['member_id' => $member->id])->assertRedirect();

    $this->travelTo(Carbon::parse('2027-01-06 09:00:00', 'Asia/Irkutsk'));
    foreach ([$old, $beforeJoin, $played, $notAttended, $gap] as $entry) {
        app(AttendanceReport::class)->confirm($entry->game, [$entry->id]);
    }

    $history = route('play.account', ['section' => 'played']);
    $this->actingAs($member, 'participant')->get($history)->assertOk()
        ->assertSeeText($played->game->name)
        ->assertDontSeeText($beforeJoin->game->name)->assertDontSeeText($notAttended->game->name)
        ->assertDontSeeText($gap->game->name)->assertDontSeeText($noReport->game->name);
    $this->get(route('play.feedback.show', $played))->assertOk()->assertDontSeeText('Отзывы команды');
    $this->get(route('play.feedback.show', $gap))->assertNotFound();
    $this->actingAs($captain, 'participant')->get($history)
        ->assertSeeText($beforeJoin->game->name)->assertDontSeeText($old->game->name);

    joinForFeedback($captain, $member, $team);
    $this->travelTo(Carbon::parse('2027-01-07 09:00:00', 'Asia/Irkutsk'));
    app(AttendanceReport::class)->confirm($afterRejoin->game, [$afterRejoin->id]);
    $this->actingAs($member, 'participant')->get($history)->assertOk()
        ->assertSeeTextInOrder([$afterRejoin->game->name, $played->game->name])->assertDontSeeText($gap->game->name);
});

it('requires permission to reply, preserves the draft and marks a review processed on first staff open', function () {
    $captain = feedbackPlayer('101');
    $member = feedbackPlayer('102', enabled: false);
    $outsider = feedbackPlayer('103');
    $this->actingAs($captain, 'participant')->post(route('play.teams.store'), ['name' => 'Компас']);
    $team = $captain->teams()->sole();
    joinForFeedback($captain, $member, $team);
    $row = feedbackGame($team, 'Первая игра', '2027-01-02 19:00:00');
    $this->travelTo(Carbon::parse('2027-01-03 09:00:00', 'Asia/Irkutsk'));
    app(AttendanceReport::class)->confirm($row->game, [$row->id]);

    $show = route('play.feedback.show', $row);
    $store = route('play.feedback.store', $row);
    $this->actingAs($outsider, 'participant')->get($show)->assertNotFound();
    $this->post($store, ['rating' => 5])->assertNotFound();
    $this->actingAs($member, 'participant')->post($store, ['rating' => 4, 'comment' => 'Хорошие вопросы'])->assertRedirect($show);
    expect(GameFeedback::count())->toBe(0);
    $this->get($show)->assertOk()->assertSeeText('Хорошие вопросы')->assertSeeText('Личные сообщения включены');

    $staff = User::factory()->create();
    $indicator = Livewire::actingAs($staff, 'web')->test(FeedbackIndicator::class)->assertSet('unread', 0);
    $this->actingAs($member, 'participant')->from($show)->post($store, ['rating' => 6])->assertSessionHasErrors('rating');
    $this->post($store, ['rating' => 4, 'comment' => 'Хорошие вопросы'])->assertRedirect($show);
    $review = GameFeedback::query()->sole();
    $this->actingAs($captain, 'participant')->get($show)->assertSeeText('Хорошие вопросы');
    $this->post($store, ['rating' => 5])->assertRedirect($show);
    expect($review->fresh()->rating)->toBe(4);
    $indicator->call('refreshFeedback')->assertSet('unread', 2)->assertDispatched('toast-show');
    $this->actingAs($staff, 'web')->get(route('admin.feedback.index'))->assertOk()->assertSeeText('Новый');
    expect($review->fresh()->processed_at)->toBeNull();
    $this->get(route('admin.feedback.show', $review))->assertOk()->assertSeeText('Прочитано')
        ->assertSee(route('admin.client-chat', ['contact' => $member->id]));
    expect($review->fresh()->processed_at)->not->toBeNull();
    $readAt = $review->fresh()->processed_at->toDateTimeString();
    $filters = ['game_id' => $row->game_id, 'rating' => 4, 'needs_reply' => 1];
    $update = route('admin.feedback.update', ['feedback' => $review] + $filters);
    $list = route('admin.feedback.index', $filters);
    $this->patch($update, ['needs_reply' => 1])->assertRedirect(route('admin.feedback.show', ['feedback' => $review] + $filters));
    $secondStaff = User::factory()->create();
    $this->travel(1)->minute();
    $this->actingAs($secondStaff, 'web')->get($list)->assertOk()
        ->assertSeeText($member->name)->assertDontSeeText($captain->name);
    $this->get(route('admin.feedback.show', $review))->assertOk()->assertSeeText('Снять отметку');
    expect($review->fresh()->processed_at->toDateTimeString())->toBe($readAt);
    $indicator->call('refreshFeedback')->assertSet('unread', 1);
    $this->actingAs($member, 'participant')->post($store, ['rating' => 3])->assertRedirect($show);
    expect($review->fresh()->processed_at)->toBeNull()->and($review->fresh()->edited)->toBeTrue()
        ->and($review->fresh()->needs_reply)->toBeTrue();
    $this->actingAs($secondStaff, 'web')->get($list)->assertOk()->assertSeeText('По выбранным фильтрам отзывов нет.');
    $this->patch($update, ['needs_reply' => 0])->assertRedirect();
    expect($review->fresh()->needs_reply)->toBeFalse();
    $this->actingAs($member, 'participant')->delete(route('play.teams.members.remove', $team), ['member_id' => $member->id])->assertRedirect();
    $this->get($show)->assertOk()->assertSeeText('Ваш отзыв')->assertDontSeeText('Отзывы команды');
    expect(GameFeedback::count())->toBe(2);
});

it('sends one invitation per eligible player after the report and keeps the login destination', function () {
    $captain = feedbackPlayer('101');
    $member = feedbackPlayer('102');
    $disabled = feedbackPlayer('103', enabled: false);
    $late = feedbackPlayer('104');
    $this->actingAs($captain, 'participant')->post(route('play.teams.store'), ['name' => 'Компас']);
    $team = $captain->teams()->sole();
    joinForFeedback($captain, $member, $team);
    joinForFeedback($captain, $disabled, $team);
    $row = feedbackGame($team, 'Первая игра', '2027-01-02 19:00:00');
    $this->travelTo(Carbon::parse('2027-01-03 09:00:00', 'Asia/Irkutsk'));
    joinForFeedback($captain, $late, $team);
    app(AttendanceReport::class)->confirm($row->game, [$row->id]);

    ClientMessage::query()->where('kind', 'team_access')->delete();
    $feedbackScenario = MessageScenario::query()->where('default_key', MessageScenario::FEEDBACK_DEFAULT)->sole();
    $feedbackScenario->forceFill(['created_at' => now()->subDay()])->save();
    $disabledScenario = MessageScenario::create([
        'name' => 'Выключенный сценарий', 'event' => MessageScenario::AFTER_GAME,
        'audience' => 'attended', 'timing' => 'minutes', 'offset' => 3,
        'template' => '{game}', 'enabled' => false,
    ]);
    $staff = User::factory()->create();
    $card = Livewire::actingAs($staff, 'web')->test(GameShow::class, ['game' => $row->game->fresh()])
        ->assertSeeText('Видят игру в кабинете: 3')
        ->assertSeeText('Можно поставить в очередь: 2')
        ->call('toggleReadinessDetails', $row->id)
        ->assertSeeText('Клиент не включил уведомления об играх')
        ->assertSeeText('Вступил после игры или вышел до её начала.');
    $card->call('selectReadinessScenario', (string) $disabledScenario->id)
        ->assertSeeText('Сценарий выключен.')->assertSeeText('Можно поставить в очередь: 0');
    $card->call('selectReadinessScenario', (string) $feedbackScenario->id)
        ->assertSeeText('Можно поставить в очередь: 2')->assertDontSeeText('Сценарий выключен.');
    expect(ClientMessage::where('kind', 'after_game')->count())->toBe(0);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $this->artisan('clients:deliver')->assertSuccessful();
    $this->artisan('clients:deliver')->assertSuccessful();
    $url = route('play.feedback.show', $row);
    expect(ClientMessage::where('kind', 'after_game')->where('status', 'sent')->pluck('participant_id')->all())->toBe([$captain->id, $member->id]);
    $card->call('$refresh')->assertSeeText('Можно поставить в очередь: 0')->assertSeeText('Принято мессенджером · 2');
    Http::assertSentCount(2);
    foreach ([$captain, $member] as $recipient) {
        Http::assertSent(fn (Request $request) => $request['chat_id'] === $recipient->messenger_id && str_contains($request['text'], $url));
    }
    $this->post(route('play.logout'))->assertRedirect();
    $this->get($url)->assertRedirect(route('play.login'))->assertSessionHas('play.feedback_return', $row->id);

    config()->set([
        'services.participant_oauth.vk.client_id' => '67890',
        'services.participant_oauth.vk.redirect_uri' => 'https://play.example.test/play/auth/vk/callback',
    ]);
    $member->forceFill(['provider' => 'vk'])->save();
    $this->get(route('play.auth.redirect', ['provider' => 'vk']))->assertRedirect();
    $state = session('participant.oauth.state');
    Http::fake([
        'https://id.vk.ru/oauth2/auth' => Http::response(['state' => $state, 'user_id' => 102, 'access_token' => 'vk-test-token']),
        'https://id.vk.ru/oauth2/user_info' => Http::response(['user' => ['user_id' => '102', 'first_name' => 'Игрок']]),
    ]);
    $this->get(route('play.auth.callback', ['provider' => 'vk', 'state' => $state, 'code' => 'test-code', 'device_id' => 'test-device']))
        ->assertRedirect($url)->assertSessionMissing('play.feedback_return');
    $this->get($url)->assertOk()->assertSeeText('Первая игра');
});
