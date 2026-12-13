<?php

use App\Livewire\Admin\BulkOutreach;
use App\Models\Campaign;
use App\Models\OutreachItem;
use App\Models\Participant;
use App\Models\User;
use App\Services\Outreach\Composer;
use App\Services\Outreach\Tracking;
use App\Services\RegistrationNotifications\Messenger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

function outreachMarkdownDoc(): array
{
    $games = [
        ['🧠 ', 'Мозгобойня. Классическая', 'https://quizuu.ru/games/101?src=post&day=8', 'Семь туров, вопросы на знания и логику.'],
        ['🎶 ', 'Королевский Туц', 'https://quizuu.ru/games/102', 'Финал сезона!'],
    ];
    $lines = [['content' => [['type' => 'text', 'text' => 'Конец сезона уже близко! 👑']]], []];
    foreach ($games as [$emoji, $name, $url, $description]) {
        $lines[] = ['content' => [
            ['type' => 'text', 'text' => $emoji],
            ['type' => 'text', 'text' => $name, 'marks' => [['type' => 'bold'], ['type' => 'link', 'attrs' => ['href' => $url]]]],
        ]];
        $lines[] = ['content' => [['type' => 'text', 'text' => $description]]];
        $lines[] = [];
    }
    array_pop($lines);

    return ['type' => 'doc', 'content' => array_map(fn ($line) => ['type' => 'paragraph'] + $line, $lines)];
}

function outreachMarkdownForm(array $blocks): array
{
    return ['channel' => '', 'versions' => ['common' => $blocks], 'plainVk' => true];
}

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'services.participant_oauth.telegram.client_id' => '123',
        'services.participant_notifications.telegram.bot_token' => '123:test',
        'services.participant_notifications.vk.group_id' => '456',
        'services.participant_notifications.vk.group_token' => 'test',
    ]);
});

it('sends two bold links with exact UTF-16 ranges for text, photo and video', function ($type, $method, $extension) {
    Storage::fake('local');
    $file = $extension ? Str::uuid().'.'.$extension : null;
    if ($file) {
        Storage::disk('local')->put('outreach/'.$file, 'fixture');
    }
    $button = ['row' => 1, 'label' => 'Игры', 'url' => 'https://quizuu.ru/'];
    $form = outreachMarkdownForm([['type' => $type, 'file' => $file, 'doc' => outreachMarkdownDoc(), 'buttons' => [$button]]]);
    $team = 'Кот_и [Ёж] 🎲';
    [$block] = Composer::prepare($form, 'telegram', ['{team}' => $team], []);
    expect($block['text'])->toStartWith('«'.$team."»\nКонец сезона уже близко! 👑\n\n🧠 Мозгобойня.")
        ->and($block['entities'])->toHaveCount(4);
    $utf16 = mb_convert_encoding($block['text'], 'UTF-16LE', 'UTF-8');
    foreach (array_chunk($block['entities'], 2) as $index => [$bold, $link]) {
        expect($bold['type'])->toBe('bold')->and($link['type'])->toBe('text_link')
            ->and([$bold['offset'], $bold['length']])->toBe([$link['offset'], $link['length']])
            ->and(mb_convert_encoding(substr($utf16, $link['offset'] * 2, $link['length'] * 2), 'UTF-8', 'UTF-16LE'))
            ->toBe(['Мозгобойня. Классическая', 'Королевский Туц'][$index]);
    }

    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
    $participant = new Participant;
    $participant->forceFill(['provider' => 'telegram', 'messenger_id' => '11']);
    expect(app(Messenger::class)->campaign($participant, 'test', $block)['status'])->toBe('sent');
    Http::assertSent(function ($request) use ($type, $method, $block) {
        $caption = $type !== 'text';
        $data = $caption ? array_column($request->data(), 'contents', 'name') : $request->data();
        expect($data[$caption ? 'caption' : 'text'])->toBe($block['text'])
            ->and($caption ? json_decode($data['caption_entities'], true) : $data['entities'])->toBe($block['entities'])
            ->and($caption ? json_decode($data['reply_markup'], true) : $data['reply_markup'])->toBe(['inline_keyboard' => $block['buttons']])
            ->and($data)->not->toHaveKey('parse_mode');

        return str_ends_with($request->url(), '/'.$method);
    });
})->with([
    ['text', 'sendMessage', null],
    ['photo', 'sendPhoto', 'jpg'],
    ['video', 'sendVideo', 'mp4'],
]);

it('uses one VK address for a link spanning several styles and previews before consent', function () {
    $doc = outreachMarkdownDoc();
    $link = $doc['content'][2]['content'][1];
    $href = $link['marks'][1]['attrs']['href'];
    $doc['content'][2]['content'][1]['text'] = 'Мозгобойня. ';
    $doc['content'][2]['content'][] = ['type' => 'text', 'text' => 'Классическая', 'marks' => [$link['marks'][1], ['type' => 'italic']]];
    $form = outreachMarkdownForm([['type' => 'text', 'doc' => $doc]]);
    $form['plainVk'] = false;
    expect(fn () => Composer::prepare($form, 'vk', [], []))->toThrow(InvalidArgumentException::class, 'Подтвердите');
    [$preview] = Composer::prepare($form, 'vk', [], [], preview: true);
    expect($preview['text'])->toContain("🧠 Мозгобойня. Классическая ($href)\nСемь туров")
        ->and(substr_count($preview['text'], $href))->toBe(1)
        ->and($preview['entities'])->toBeEmpty();

    $tracked = Tracking::preview($preview, true);
    expect($tracked['text'])->toContain(Tracking::placeholder())
        ->and($tracked['entities'][0]['url'])->toBe($href)
        ->and($tracked['entities'][1]['url'])->toBe('https://quizuu.ru/games/102');

    $form['versions']['vk'] = [['type' => 'text', 'doc' => ['content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Отдельный анонс ВКонтакте']]]]]]];
    expect(Composer::prepare($form, 'vk', [], [])[0]['text'])->toBe('Отдельный анонс ВКонтакте')
        ->and(Composer::prepare($form, 'telegram', [], [])[0]['text'])->toContain('Мозгобойня. Классическая');
});

it('blocks unresolved Markdown at test and schedule while allowing old draft text and explicit literals', function () {
    $staff = User::factory()->create();
    $vk = Participant::forceCreate([
        'provider' => 'vk', 'provider_subject' => '2', 'messenger_id' => '22', 'name' => 'Анна',
        'marketing_consent_at' => now(), 'chat_allowed_at' => now(),
    ]);
    config(['outreach.tests.'.$staff->id.'.vk' => ['id' => $vk->id, 'address' => '22']]);
    $literal = '**[Игра](https://quizuu.ru/games/101)';
    $field = 'versions.common.0.doc.content.0.content';
    $node = ['type' => 'text', 'text' => $literal];
    $ui = Livewire::actingAs($staff)->test(BulkOutreach::class)->call('createCampaign')
        ->set('audience', 'all')->set('channel', 'vk')->set($field, [$node])
        ->set('start', now('Asia/Irkutsk')->addHour()->format('Y-m-d\TH:i'))
        ->call('go', 2)->call('saveDraft')->assertHasNoErrors();
    expect(Campaign::first()->form['versions']['common'][0]['doc']['content'][0]['content'])->toBe([$node]);
    $ui->call('testMessage')->assertHasErrors('campaign')->call('go', 3)->call('review')->assertSet('confirmation', null);
    expect($ui->get('plan')['errors'][0])->toContain('vk · сообщение 1', $literal);
    Http::assertNothingSent();

    $node['marks'] = [['type' => 'outreachLiteral', 'attrs' => ['confirmed' => true]]];
    $ui->set($field, [$node])->call('saveDraft')->assertHasNoErrors()->call('openCampaign', Campaign::first()->id);
    expect($ui->get('markdownWarnings')['vk'])->toBeEmpty();
    Http::fake(['*Allowed' => Http::response(['response' => ['is_allowed' => 1]]), '*messages.send' => Http::response(['response' => 42])]);
    $ui->call('testMessage')->assertHasNoErrors()->call('review')->call('confirmCampaign')->assertHasNoErrors();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'messages.send') && $request['message'] === $literal);
    expect(OutreachItem::first()->payload['text'])->toBe($literal)->and(Campaign::first()->status)->toBe('scheduled');
});

it('sends tracked test links to VK without recording campaign clicks', function () {
    $staff = User::factory()->create();
    $vk = Participant::forceCreate(['provider' => 'vk', 'provider_subject' => '2', 'messenger_id' => '22', 'name' => 'Анна', 'chat_allowed_at' => now()]);
    config(['outreach.tests.'.$staff->id.'.vk' => ['id' => $vk->id, 'address' => '22']]);
    $destination = 'https://quizuu.ru/games/101?src=post&day=8';
    $link = null;
    Http::fake(function ($request) use (&$link) {
        if (str_ends_with($request->url(), 'messages.send')) {
            preg_match('~\((http[^)]+)\)~', $request['message'], $match);
            $link = $match[1];

            return Http::response(['response' => 42]);
        }

        return Http::response(['response' => ['is_allowed' => 1]]);
    });
    $ui = Livewire::actingAs($staff)->test(BulkOutreach::class)->call('createCampaign')
        ->set('audience', 'all')->set('channel', 'vk')->set('versions.common.0.doc', outreachMarkdownDoc())
        ->set('tracking', true)->set('plainVk', true)->call('go', 2);
    $preview = $ui->get('previews')['vk'][0];
    expect($preview['text'])->toContain(Tracking::placeholder())->and($preview['entities'][0]['url'])->toBe($destination);
    $ui->call('testMessage')->assertHasNoErrors();
    expect($link)->toBeString()->not->toBe(Tracking::placeholder());
    $this->get($link)->assertRedirect($destination);
    expect(DB::table('outreach_links')->count())->toBe(0);
});

it('validates final caption size, count of entities and active link destinations', function () {
    Storage::fake('local');
    $file = Str::uuid().'.jpg';
    Storage::disk('local')->put('outreach/'.$file, 'fixture');
    $doc = outreachMarkdownDoc();
    $doc['content'][0]['content'][0]['text'] = str_repeat('а', 1024);
    $form = outreachMarkdownForm([['type' => 'photo', 'file' => $file, 'doc' => $doc]]);
    expect(fn () => Composer::prepare($form, 'telegram', [], []))->toThrow(InvalidArgumentException::class, 'при лимите 1024');

    $nodes = array_merge(...array_fill(0, 101, [['type' => 'text', 'text' => 'Да', 'marks' => [['type' => 'bold']]], ['type' => 'text', 'text' => ' ']]));
    $form['versions']['common'][0]['doc']['content'] = [['type' => 'paragraph', 'content' => $nodes]];
    expect(fn () => Composer::prepare($form, 'telegram', [], []))->toThrow(InvalidArgumentException::class, 'диапазонов оформления 101');

    foreach (['javascript:alert(1)', 'https://localhost/a', 'https://10.0.0.1/a', 'https://quizuu.ru/%2561dmin/users'] as $url) {
        $form['versions']['common'][0]['doc']['content'][0]['content'] = [['type' => 'text', 'text' => 'Игра', 'marks' => [['type' => 'link', 'attrs' => ['href' => $url]]]]];
        expect(fn () => Composer::prepare($form, 'telegram', [], [], preview: true))->toThrow(InvalidArgumentException::class, 'публичная ссылка');
    }
    Livewire::actingAs(User::factory()->create())->test(BulkOutreach::class)->call('createCampaign')
        ->set('versions.common.0.doc.content.0.content', $form['versions']['common'][0]['doc']['content'][0]['content'])
        ->call('saveDraft')->assertHasErrors('campaign');
    expect(Campaign::count())->toBe(0);
});

it('keeps a variable value whole and preserves a formatting range enclosing a link', function () {
    $bold = ['type' => 'bold'];
    $link = ['type' => 'link', 'attrs' => ['href' => 'https://quizuu.ru/']];
    $doc = ['content' => [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => '{team} ', 'marks' => [$bold]],
        ['type' => 'text', 'text' => 'игра', 'marks' => [$bold, $link]],
        ['type' => 'text', 'text' => ' сегодня', 'marks' => [$bold]],
    ]]]];
    $name = 'Кот_и [Ёж] 🎲';
    [$block] = Composer::prepare(outreachMarkdownForm([['type' => 'text', 'doc' => $doc]]), 'telegram', ['{team}' => $name], []);
    expect($block['text'])->toBe($name.' игра сегодня')->and($block['entities'])->toBe([
        ['type' => 'bold', 'offset' => 0, 'length' => Composer::length($block['text'])],
        ['type' => 'text_link', 'url' => 'https://quizuu.ru/', 'offset' => Composer::length($name.' '), 'length' => 4],
    ]);
});
