<?php

use App\Livewire\Admin\BulkOutreach;
use App\Models\Campaign;
use App\Models\ClientMessage;
use App\Models\Game;
use App\Models\OutreachItem;
use App\Models\Participant;
use App\Models\Player;
use App\Models\Product;
use App\Models\User;
use App\Services\Outreach\Composer;
use App\Services\Outreach\Media;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.participant_oauth.telegram.client_id' => '123', 'services.participant_notifications.telegram.bot_token' => '123:test', 'services.participant_notifications.vk.group_id' => '456', 'services.participant_notifications.vk.group_token' => 'test']);
    $this->staff = User::factory()->create();
    $this->person = Participant::forceCreate(['provider' => 'telegram', 'provider_subject' => '1', 'messenger_id' => '11', 'name' => 'Кот_и [Ёж] 🎲', 'marketing_consent_at' => now(), 'chat_allowed_at' => now(), 'notification_status' => Participant::DISABLED]);
});
function outreachBuilder(User $user)
{
    return Livewire::actingAs($user)->test(BulkOutreach::class)->call('createCampaign')
        ->set('audience', 'all')->set('channel', 'telegram')
        ->set('versions.common.0.doc.content.0.content', [['type' => 'text', 'text' => '🎲 '], ['type' => 'text', 'text' => '{player}', 'marks' => [['type' => 'bold']]]])
        ->call('changeBlock', 0, 'copy')->call('go', 3);
}
test('outreach pins accounts, uses UTF16 offsets and checks opt out between blocks', function () {
    $p = $this->person;
    Http::fake(function ($request) use ($p) {
        expect($request['chat_id'])->toBe('11')->and($request['entities'][0]['offset'])->toBe(3)->and($request['text'])->toBe('🎲 '.$p->name);
        $p->setMarketingChoice(false);
        $p->save();

        return Http::response(['ok' => true, 'result' => ['message_id' => 7]]);
    });
    $ui = outreachBuilder($this->staff)->call('review')->call('confirmCampaign')->assertHasNoErrors()->assertSet('step', 4);
    $this->artisan('clients:deliver');
    $this->artisan('clients:deliver');
    Http::assertSentCount(1);
    expect(OutreachItem::orderBy('id')->pluck('status')->all())->toBe(['sent', 'skipped']);
    expect(Campaign::first()->status)->toBe('issues');
    $ui->call('openCampaign', Campaign::first()->id, true)->assertSet('everyone', false)->assertSet('start', '');
    expect(Campaign::count())->toBe(2);
});
test('outreach schedule uses local minutes, conflict protection and cancellation', function () {
    $this->travelTo(now('UTC')->startOfMinute());
    $ui = outreachBuilder($this->staff)->call('saveDraft');
    $id = Campaign::first()->id;
    $other = Livewire::test(BulkOutreach::class)->call('openCampaign', $id);
    $ui->set('title', 'Анонс')->call('saveDraft');
    $other->set('title', 'Изменено')->call('saveDraft')->assertHasErrors('campaign');
    $ui->set('start', now('Asia/Irkutsk')->subMinute()->format('Y-m-d\TH:i'))->call('review')->assertHasErrors('campaign')
        ->set('start', now('Asia/Irkutsk')->addHour()->format('Y-m-d\TH:i'))->call('review')->call('confirmCampaign')->assertHasNoErrors();
    expect(Campaign::first()->starts_at->equalTo(now('UTC')->addHour()))->toBeTrue();
    $this->artisan('clients:deliver');
    $ui->call('changeState', 'edit')->assertSet('step', 3);
    $this->travel(61)->minutes();
    $this->artisan('clients:deliver');
    expect(OutreachItem::count())->toBe(0);
    Http::assertNothingSent();
});
test('outreach rechecks address on confirmation and pauses delayed launch', function () {
    $ui = outreachBuilder($this->staff)->call('review');
    $this->person->update(['messenger_id' => '99']);
    $ui->call('confirmCampaign')->assertHasErrors('campaign');
    expect(Campaign::count())->toBe(0);
    $ui->call('review')->call('confirmCampaign')->assertHasNoErrors();
    $this->travel(16)->minutes();
    $this->artisan('clients:deliver');
    expect(Campaign::first()->status)->toBe('review');
});
test('outreach respects retry_after and never repeats ambiguous Telegram delivery', function () {
    Http::fake(['*' => Http::sequence()->push(['error_code' => 429, 'parameters' => ['retry_after' => 120]], 429)->pushStatus(503)]);
    outreachBuilder($this->staff)->call('review')->call('confirmCampaign');
    $this->artisan('clients:deliver');
    $this->travel(90)->seconds();
    $this->artisan('clients:deliver');
    Http::assertSentCount(1);
    $this->travel(31)->seconds();
    $this->artisan('clients:deliver');
    $this->artisan('clients:deliver');
    Http::assertSentCount(2);
    expect(OutreachItem::orderBy('id')->pluck('status')->all())->toBe(['unknown', 'skipped']);
});
test('outreach retries only definite failures, resumes sequence and tracks links', function () {
    Http::fake(['*' => Http::sequence()->push(['error_code' => 400], 400)->push(['ok' => true, 'result' => ['message_id' => 1]])->push(['ok' => true, 'result' => ['message_id' => 2]])]);
    $ui = outreachBuilder($this->staff)->set('tracking', true)
        ->set('versions.common.0.buttons', [['label' => 'Игра', 'row' => 1, 'url' => 'https://quizuu.ru/']])
        ->call('review')->call('confirmCampaign');
    $this->artisan('clients:deliver');
    $ui->call('changeState', 'retry')->assertHasNoErrors();
    $this->artisan('clients:deliver');
    expect(ClientMessage::where('status', 'sent')->count())->toBe(2)->and(Campaign::first()->status)->toBe('done');
    $url = OutreachItem::first()->payload['buttons'][0][0]['url'];
    $this->get($url.'?url=https://example.com')->assertRedirect('https://quizuu.ru/');
    $this->get($url);
    $this->get($url, ['User-Agent' => 'TelegramBot']);
    expect(DB::table('outreach_links')->value('hits'))->toBe(2);
    $this->person->delete();
    expect(OutreachItem::count())->toBe(2);
});
test('outreach VK open_link and test chats are isolated from the main delivery', function () {
    url()->forceRootUrl('https://quizuu.ru');
    $vk = Participant::forceCreate(['provider' => 'vk', 'provider_subject' => '2', 'messenger_id' => '22', 'name' => 'Анна', 'marketing_consent_at' => now(), 'chat_allowed_at' => now()]);
    config(['outreach.tests.'.$this->staff->id.'.vk' => ['id' => $vk->id, 'address' => '22']]);
    Http::fake(['*Allowed' => Http::response(['response' => ['is_allowed' => 1]]), '*messages.send' => Http::response(['response' => 123])]);
    $ui = outreachBuilder($this->staff)->set('channel', 'vk')->set('plainVk', true)->set('versions.common.0.buttons', [['label' => 'Игры', 'url' => 'schedule', 'row' => 1]])
        ->call('testMessage')->assertHasNoErrors();
    expect(ClientMessage::count())->toBe(0)->and(Campaign::count())->toBe(0);
    Http::assertSent(fn ($r) => isset($r['keyboard']) && json_decode($r['keyboard'], true)['buttons'][0][0]['action']['type'] === 'open_link');
    $ui->call('review')->call('confirmCampaign');
    $this->artisan('clients:deliver');
    expect(ClientMessage::where('status', 'sent')->count())->toBe(2);
});
test('outreach rejects unsafe links and protects private uploads', function () {
    Storage::fake('local');
    $file = Media::upload(UploadedFile::fake()->image('quiz.png'), 'photo');
    $this->get(route('outreach.media', $file['file']))->assertRedirect();
    $this->actingAs($this->staff)->get(route('outreach.media', $file['file']))->assertOk();
    foreach (['javascript:alert(1)', 'https://quizuu.ru/%61dmin/users', '/admin'] as $url) {
        expect(fn () => Composer::url($url))->toThrow(InvalidArgumentException::class);
    }
});
test('outreach stop leaves accepted blocks intact', function () {
    $ui = outreachBuilder($this->staff)->call('review')->call('confirmCampaign');
    Http::fake(function () use ($ui) {
        $ui->call('changeState', 'stop');

        return Http::response(['ok' => true, 'result' => ['message_id' => 123]]);
    });
    $this->artisan('clients:deliver');
    expect(OutreachItem::orderBy('id')->pluck('status')->all())->toBe(['sent', 'stopped']);
});
test('outreach selects one linked account by inbound time and honors the explicit choice', function () {
    $player = Player::create(['name' => 'Алексей', 'phone' => '79001119999']);
    $this->person->forceFill(['player_id' => $player->id])->save();
    $vk = Participant::forceCreate(['provider' => 'vk', 'provider_subject' => '2', 'messenger_id' => '22', 'name' => 'VK', 'marketing_consent_at' => now(), 'last_inbound_at' => now(), 'player_id' => $player->id]);
    $ui = outreachBuilder($this->staff)->set('channel', '')->set('plainVk', true);
    expect($ui->get('plan')['series'])->toBe(['telegram' => 0, 'vk' => 1]);
    $ui->set('choices.'.$player->id, (string) $this->person->id);
    expect($ui->get('plan')['series'])->toBe(['telegram' => 1, 'vk' => 0]);
    $this->person->setMarketingChoice(false);
    $this->person->save();
    $ui->call('review')->assertSet('confirmation', null);
    $ui->set('channel', 'telegram')->call('review')->assertSet('confirmation', null);
});
test('outreach prepares 600 teams across pages without losing SMS exceptions', function () {
    foreach (array_chunk(range(1, 600), 100) as $batch) {
        DB::table('teams')->insert(array_map(fn ($i) => ['current_name' => 'Команда '.$i, 'phone' => (string) (79000000000 + $i), 'captain_participant_id' => $this->person->id], $batch));
    }
    $ui = Livewire::actingAs($this->staff)->test(BulkOutreach::class)->call('createCampaign')->set('channel', 'telegram')->call('selectAll')
        ->call('toggle', DB::table('teams')->min('id'))->call('setPage', 20)->call('toggle', DB::table('teams')->max('id'))->call('saveDraft')->assertHasNoErrors();
    $ui->call('openCampaign', Campaign::first()->id);
    expect(count($ui->get('selected')))->toBe(598)->and(substr_count($ui->get('selectedPhoneList'), ','))->toBe(597);
});
test('outreach changed game prevents scheduled launch', function () {
    $product = Product::create(['name' => 'Квиз']);
    $game = Game::create(['product_id' => $product->id, 'category_id' => $product->categories()->create(['name' => 'Кино'])->id, 'name' => 'Кино', 'played_at' => now()->addWeek(), 'cost' => 0]);
    $ui = outreachBuilder($this->staff)->set('gameId', (string) $game->id)->set('start', now('Asia/Irkutsk')->addHour()->format('Y-m-d\TH:i'))->call('review')->call('confirmCampaign')->assertHasNoErrors();
    $game->update(['name' => 'Другая игра']);
    $this->travel(61)->minutes();
    $this->artisan('clients:deliver');
    expect(Campaign::first()->status)->toBe('review');
    Http::assertNothingSent();
});
test('outreach never transfers an approved series to a replacement captain', function () {
    $team = $this->person->teams()->create(['current_name' => 'Команда']);
    Livewire::actingAs($this->staff)->test(BulkOutreach::class)->call('createCampaign')->set('channel', 'telegram')->call('selectAll')
        ->set('versions.common.0.doc.content.0.content', [['type' => 'text', 'text' => 'Здравствуйте!']])->call('go', 3)->call('review')->call('confirmCampaign')->assertHasNoErrors();
    $team->forceFill(['captain_participant_id' => null])->save();
    $this->artisan('clients:deliver');
    expect(OutreachItem::first()->status)->toBe('skipped');
    Http::assertNothingSent();
});

test('outreach reschedules across midnight and runs once without a browser', function () {
    $this->travelTo(Carbon::parse('2026-12-13 15:00:00', 'UTC'));
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 17]])]);
    $ui = outreachBuilder($this->staff)->set('start', '2026-12-14T00:01')->call('review')->call('confirmCampaign');
    $ui->set('start', '2026-12-14T00:15')->call('changeState', 'move')->assertHasNoErrors();
    expect(Campaign::first()->starts_at->toDateTimeString())->toBe('2026-12-13 16:15:00');
    unset($ui);
    $this->travel(74)->minutes();
    $this->artisan('clients:deliver');
    Http::assertNothingSent();
    $this->travel(1)->minute();
    $this->artisan('clients:deliver');
    $this->artisan('clients:deliver');
    Http::assertSentCount(2);
    expect(Campaign::first()->status)->toBe('done');
});

test('outreach expired request does not replay a possibly accepted block', function () {
    outreachBuilder($this->staff)->call('review')->call('confirmCampaign');
    Campaign::first()->update(['status' => 'running']);
    OutreachItem::first()->update(['status' => 'sending', 'attempts' => 1]);
    $this->travel(4)->minutes();
    $this->artisan('clients:deliver');
    Http::assertNothingSent();
    expect(OutreachItem::orderBy('id')->pluck('status')->all())->toBe(['unknown', 'skipped']);
});
