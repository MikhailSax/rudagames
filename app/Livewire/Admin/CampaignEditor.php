<?php

namespace App\Livewire\Admin;

use App\Models\Campaign;
use App\Models\Game;
use App\Models\OutreachItem;
use App\Models\Participant;
use App\Services\Outreach\Audience;
use App\Services\Outreach\Composer;
use App\Services\Outreach\Delivery;
use App\Services\Outreach\MarkdownWarnings;
use App\Services\Outreach\Media;
use App\Services\Outreach\Tracking;
use App\Services\RegistrationNotifications\Messenger;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithFileUploads;

trait CampaignEditor
{
    use WithFileUploads;

    #[Locked]
    public int $step = 0;

    #[Locked]
    public ?int $recordId = null;

    #[Locked]
    public int $revision = 0;

    #[Locked]
    public string $draftKey = '';

    #[Locked]
    public ?array $confirmation = null;

    #[Locked]
    public ?int $savedRecipientCount = null;

    #[Locked]
    public ?array $undoBlock = null;

    #[Locked]
    public array $players = [];

    public $exceptions = [];

    #[Locked]
    public bool $everyone = false;

    #[Url]
    public string $tab = '';

    public array $filters = ['title' => '', 'channel' => '', 'status' => '', 'from' => '', 'to' => ''];

    public string $title = '';

    public string $audience = 'teams';

    public string $gameId = '';

    public string $start = '';

    public string $version = 'common';

    public string $search = '';

    public string $example = '';

    public string $notice = '';

    public string $testChannel = '';

    public string $reportStatus = '';

    public bool $tracking = false;

    public bool $plainVk = false;

    public array $versions = [];

    public array $choices = [];

    public array $uploads = [];

    private const FIELDS = ['title', 'audience', 'channel', 'gameId', 'versions', 'tracking', 'plainVk', 'start', 'lifecycleFilter', 'activityFilter', 'favoriteProductFilter', 'selectedGameIds', 'gameMatch', 'selected', 'players', 'everyone', 'exceptions', 'choices', 'step', 'version', 'gameSearch', 'search'];

    public function updating(string $key, mixed $value): void
    {
        if ($key === 'channel') {
            abort_unless(is_string($value) && isset(Campaign::CHANNELS[$value]), 422);
        }
        if ($key === 'audience') {
            abort_unless(is_string($value) && isset(Campaign::AUDIENCES[$value]), 422);
        }
        if ($key === 'version') {
            abort_unless(in_array($value, ['common', 'telegram', 'vk'], true), 422);
        }
        if ($key === 'gameId') {
            abort_unless($value === '' || ctype_digit((string) $value), 422);
        }
    }

    public function boot(): void
    {
        abort_unless(auth('web')->check(), 403);
    }

    public function createCampaign(): void
    {
        $this->reset();
        $this->step = 1;
        $this->draftKey = (string) Str::uuid();
        $this->addBlock('text');
    }

    public function go(int $step): void
    {
        abort_unless(in_array($step, [1, 2, 3]) && in_array($this->step, [1, 2, 3]), 403);
        $this->step = $step;
        $this->confirmation = null;
        $this->notice = '';
    }

    public function editPreview(string $channel): void
    {
        abort_unless(in_array($channel, Composer::channels($this->form()), true), 422);
        $this->go(2);
        $this->version = isset($this->versions[$channel]) ? $channel : 'common';
    }

    public function listing(): void
    {
        $this->reset();
        $this->dispatch('outreach-clean');
    }

    #[Computed]
    public function campaigns()
    {
        $f = $this->filters;

        return Campaign::with('creator')->withCount(['items as processed' => fn ($q) => $q->whereNotIn('status', ['waiting', 'pending', 'sending']), 'items as failures' => fn ($q) => $q->whereIn('status', ['failed', 'blocked', 'unknown'])])
            ->when($this->tab === 'sent', fn ($q) => $q->whereIn('status', ['issues', 'stopped', 'done']))
            ->when(in_array($this->tab, ['draft', 'scheduled']), fn ($q) => $q->where('status', $this->tab))
            ->when($f['title'], fn ($q, $v) => $q->where('title', 'like', "%$v%"))
            ->when($f['status'], fn ($q, $v) => $q->where('status', $v))
            ->when($f['channel'], fn ($q, $v) => $q->whereIn('channel', ['', $v]))
            ->when($f['from'], fn ($q, $v) => $q->whereRaw('coalesce(starts_at,updated_at) >= ?', [CarbonImmutable::parse($v, config('games.timezone'))->utc()]))
            ->when($f['to'], fn ($q, $v) => $q->whereRaw('coalesce(starts_at,updated_at) < ?', [CarbonImmutable::parse($v, config('games.timezone'))->addDay()->utc()]))
            ->when($this->tab === 'scheduled', fn ($q) => $q->orderBy('starts_at'))->latest('updated_at')->orderByDesc('id')->paginate(15, pageName: 'campaignPage');
    }

    #[Computed]
    public function record()
    {
        return Campaign::findOrFail($this->recordId);
    }

    #[Computed]
    public function games()
    {
        return Game::notDeleted()->upcoming()->whereNull('cancelled_at')->orderBy('played_at')->get();
    }

    #[Computed]
    public function rowCount(): int
    {
        if ($this->audience === 'teams') {
            return count($this->selected);
        }
        if (! $this->everyone) {
            return count($this->players);
        }
        $q = DB::query()->fromSub(Audience::people($this->form())->reorder(), 'people');
        foreach (array_chunk(array_keys($this->exceptions), 200) as $ids) {
            $q->whereIntegerNotInRaw('person', $ids);
        }

        return $q->count();
    }

    #[Computed]
    public function people()
    {
        return Audience::people($this->form(), $this->search)->paginate(25, pageName: 'peoplePage');
    }

    #[Computed]
    public function accounts()
    {
        return Audience::accounts($this->people->pluck('person')->all(), $this->form());
    }

    public function selectPlayers(bool $all): void
    {
        $this->everyone = $all;
        $this->players = $this->exceptions = [];
    }

    public function togglePerson(int $id): void
    {
        $key = $this->everyone ? 'exceptions' : 'players';
        if (isset($this->{$key}[$id])) {
            unset($this->{$key}[$id]);
        } else {
            $this->{$key}[$id] = true;
        }
    }

    public function separate(): void
    {
        abort_unless(in_array($this->version, ['telegram', 'vk']), 422);
        $this->versions[$this->version] ??= $this->versions['common'];
        foreach ($this->versions[$this->version] as &$block) {
            $block['id'] = (string) Str::uuid();
        }
    }

    public function inheritVersion(): void
    {
        if (in_array($this->version, ['telegram', 'vk'])) {
            unset($this->versions[$this->version]);
        }
    }

    public function addBlock(string $type): void
    {
        abort_unless(in_array($type, ['text', 'photo', 'video']), 422);
        $this->versions[$this->version][] = ['type' => $type, 'id' => (string) Str::uuid(), 'doc' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]], 'buttons' => []];
    }

    public function changeBlock(int $index, string $action, int $button = -1): void
    {
        $blocks = &$this->versions[$this->version];
        $list = &$blocks;
        if ($button >= 0) {
            $list = &$blocks[$index]['buttons'];
            $index = $button;
        }
        if ($action === 'add') {
            $blocks[$index]['buttons'][] = ['row' => 1, 'label' => '', 'url' => ''];

            return;
        }
        if ($action === 'undo' && $this->undoBlock) {
            [$version,$at,$block] = $this->undoBlock;
            array_splice($this->versions[$version], $at, 0, [$block]);
            $this->undoBlock = null;

            return;
        }
        if (! isset($list[$index])) {
            return;
        }
        $block = $list[$index];
        if ($action === 'remove') {
            if ($button < 0) {
                $this->undoBlock = [$this->version, $index, $block];
            }
            array_splice($list, $index, 1);
        } elseif ($action === 'copy') {
            $block['id'] = (string) Str::uuid();
            array_splice($list, $index + 1, 0, [$block]);
        } else {
            $target = $index + ($action === 'up' ? -1 : 1);
            if (isset($list[$target])) {
                [$list[$target],$list[$index]] = [$block, $list[$target]];
            }
        }
    }

    public function updatedUploads($file, $index): void
    {
        $b = &$this->versions[$this->version][$index];
        unset($b['file'],$b['original'],$b['appliedStart'],$b['appliedEnd']);
        try {
            $b = array_replace($b, Media::upload($file, $b['type']));
        } catch (\Throwable $e) {
            $this->addError('uploads.'.$index, $e instanceof InvalidArgumentException ? $e->getMessage() : 'Ошибка подготовки файла. Проверьте FFprobe и хранилище.');
        }
        unset($this->uploads[$index]);
    }

    public function mediaAction(int $index, string $action): void
    {
        $b = &$this->versions[$this->version][$index];
        try {
            if ($action === 'remove') {
                unset($b['original'],$b['file']);
            } elseif ($action === 'reset') {
                $b['file'] = $b['original'];
                $b['start'] = 0;
                $b['end'] = $b['duration'];
                unset($b['appliedStart'],$b['appliedEnd']);
            } else {
                $b['file'] = Media::clip($b['original'], (float) $b['start'], (float) $b['end'], (float) $b['duration']);
                $b['appliedStart'] = $b['start'];
                $b['appliedEnd'] = $b['end'];
            }
        } catch (\Throwable $e) {
            $this->addError("uploads.$index", $e instanceof InvalidArgumentException ? $e->getMessage() : 'Ошибка FFmpeg');
        }
    }

    private function form(): array
    {
        return $this->only(self::FIELDS);
    }

    private function validateForm(): void
    {
        $this->validate([
            'title' => 'max:200',
            'audience' => 'in:teams,players,all',
            'channel' => 'in:,telegram,vk',
            'gameId' => 'nullable|integer',
            'version' => 'in:common,telegram,vk',
            'versions' => 'array:common,telegram,vk',
            'versions.common' => 'present|array',
            'versions.*' => 'array|max:50',
            'versions.*.*' => 'array',
            'versions.*.*.type' => 'required|in:text,photo,video',
            'versions.*.*.id' => 'required|uuid',
            'versions.*.*.doc' => 'required|array',
            'versions.*.*.doc.content' => 'sometimes|array',
            'versions.*.*.doc.content.*.type' => 'required|in:paragraph',
            'versions.*.*.doc.content.*.content' => 'sometimes|array',
            'versions.*.*.doc.content.*.content.*.type' => 'required|in:text,hardBreak',
            'versions.*.*.doc.content.*.content.*.text' => 'sometimes|string|max:20000',
            'versions.*.*.doc.content.*.content.*.marks' => 'sometimes|array',
            'versions.*.*.doc.content.*.content.*.marks.*.type' => 'required|in:link,bold,italic,underline,strike,'.MarkdownWarnings::LITERAL,
            'versions.*.*.doc.content.*.content.*.marks.*.attrs.href' => 'sometimes|nullable|string|max:2048',
            'versions.*.*.doc.content.*.content.*.marks.*.attrs.confirmed' => 'sometimes|boolean',
            'versions.*.*.original' => 'sometimes|string',
            'versions.*.*.buttons' => 'present|array|max:64',
            'versions.*.*.buttons.*.row' => 'present|nullable|integer',
            'versions.*.*.buttons.*.url' => 'present|nullable|string',
            'versions.*.*.buttons.*.label' => 'present|nullable|string',
            'versions.*.*.file' => 'sometimes|string',
            'versions.*.*.vkVideo' => 'nullable|string',
            'choices.*' => 'nullable|integer',
        ]);
        foreach ($this->versions as $version => $blocks) {
            foreach ($blocks as $index => $block) {
                foreach (data_get($block, 'doc.content.*.content.*.marks.*', []) as $mark) {
                    if ($mark['type'] === 'link') {
                        try {
                            Composer::url($mark['attrs']['href'] ?? '');
                        } catch (InvalidArgumentException $e) {
                            throw new InvalidArgumentException($version.' · сообщение '.($index + 1).' · '.$e->getMessage());
                        }
                    }
                }
            }
        }
    }

    private function lockedRecord(array $allowed): Campaign
    {
        $c = Campaign::lockForUpdate()->find($this->recordId);
        if (! $c || $c->revision !== $this->revision || ! in_array($c->status, $allowed)) {
            throw new InvalidArgumentException('Состояние изменилось в другой вкладке или обработчике. Откройте рассылку заново.');
        }

        return $c;
    }

    private function persist(?int $recipientCount = null): Campaign
    {
        $c = $this->recordId ? $this->lockedRecord(['draft']) : new Campaign(['draft_key' => $this->draftKey, 'author' => auth('web')->id()]);
        if (! $c->exists && Campaign::where('draft_key', $this->draftKey)->exists()) {
            throw new InvalidArgumentException('Рассылка уже сохранена');
        }
        $form = $this->form();
        if ($recipientCount !== null) {
            $form['saved_recipient_count'] = $recipientCount;
        }
        $c->fill(['title' => $this->title, 'audience' => $this->audience, 'channel' => $this->channel, 'status' => 'draft', 'revision' => $this->revision + 1, 'form' => $form])->save();
        $c->logEvent('Сохранена редакция '.$c->revision);

        return $c;
    }

    private function attempt(callable $fn): void
    {
        $this->resetErrorBag();
        $this->notice = '';
        try {
            $fn();
        } catch (InvalidArgumentException|UniqueConstraintViolationException $e) {
            $this->addError('campaign', $e instanceof InvalidArgumentException ? $e->getMessage() : 'Повторный запрос. Откройте рассылку заново.');
        }
    }

    private function defaultTitle(): void
    {
        if (trim($this->title) === '') {
            $this->title = 'Рассылка от '.now(config('games.timezone'))->format('d.m.Y H:i');
        }
    }

    public function saveDraft(): void
    {
        abort_unless(in_array($this->step, [1, 2, 3]), 403);
        $this->attempt(function () {
            $this->defaultTitle();
            $this->validateForm();
            $c = DB::transaction(fn () => $this->persist(Audience::recipientCount($this->form())));
            $this->recordId = $c->id;
            $this->revision = $c->revision;
            $this->savedRecipientCount = $c->form['saved_recipient_count'];
            $this->confirmation = null;
            $this->notice = 'Сохранено в '.now(config('games.timezone'))->format('H:i:s');
            $this->dispatch('outreach-clean');
        });
    }

    public function openCampaign(int $id, bool $copy = false): void
    {
        $c = Campaign::findOrFail($id);
        unset($this->record,$this->plan,$this->stats,$this->report);
        $this->reset();
        $this->fill(array_intersect_key($c->form, array_flip(self::FIELDS)));
        $this->recordId = $id;
        $this->revision = $c->revision;
        $this->draftKey = $c->draft_key;
        if ($copy) {
            $this->recordId = null;
            $this->revision = 0;
            $this->draftKey = (string) Str::uuid();
            $this->selected = $this->players = $this->exceptions = $this->choices = [];
            $this->everyone = false;
            $this->start = '';
            $this->step = 1;
            $this->title = mb_substr('Копия · '.$c->title, 0, 200);
            $this->saveDraft();
        } elseif ($c->status !== 'draft') {
            $this->step = 4;
        } else {
            $this->savedRecipientCount = $c->form['saved_recipient_count'] ?? null;
            $this->notice = 'Сохранено '.$c->updated_at->timezone(config('games.timezone'))->format('d.m.Y H:i').' · доступность пересчитана';
        }
    }

    private function time(): CarbonImmutable
    {
        if (! $this->start) {
            return CarbonImmutable::now('UTC');
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $this->start, config('games.timezone'));
        if (! $date || $date->format('Y-m-d\TH:i') !== $this->start || ! $date->isFuture()) {
            throw new InvalidArgumentException('Выберите будущее время по Улан-Удэ');
        }

        return $date->utc();
    }

    #[Computed]
    public function plan(): array
    {
        try {
            return Audience::plan($this->form());
        } catch (InvalidArgumentException $e) {
            return ['errors' => [$e->getMessage()]];
        }
    }

    public function review(): void
    {
        abort_unless($this->step === 3, 403);
        $this->attempt(function () {
            $this->confirmation = null;
            $this->defaultTitle();
            $this->validateForm();
            $this->time();
            $plan = $this->plan;
            if (! $plan['errors']) {
                $this->confirmation = array_intersect_key($plan, array_flip(['hash', 'people', 'messages']));
            }
        });
    }

    public function confirmCampaign(): void
    {
        if (! $this->confirmation || $this->step !== 3) {
            return;
        }
        $this->attempt(function () {
            $this->validateForm();
            $c = DB::transaction(function () {
                $c = $this->persist();
                $c->starts_at = $this->time();
                $plan = Audience::plan($this->form(), fn ($row, $blocks) => Delivery::enqueue($c, $row, $blocks));
                if ($plan['errors'] || $plan['hash'] !== $this->confirmation['hash']) {
                    if ($plan['people'] !== $this->confirmation['people']) {
                        throw new InvalidArgumentException('Количество получателей изменилось с '.$this->confirmation['people'].' до '.$plan['people'].'. Проверьте сводку и подтвердите снова.');
                    }
                    throw new InvalidArgumentException('Состав или содержимое изменились. Проверьте сводку и подтвердите снова.');
                }
                $c->starts_at = $this->time();
                $c->update(['status' => $this->start ? 'scheduled' : 'queued', 'summary' => $plan]);
                $c->logEvent('Подтверждена');

                return $c;
            });
            $this->openCampaign($c->id);
            $this->dispatch('outreach-clean');
        });
        $this->confirmation = null;
    }

    public function changeState(string $action): void
    {
        $this->attempt(function () use ($action) {
            DB::transaction(function () use ($action) {
                $c = $this->lockedRecord(match ($action) {
                    'edit' => ['scheduled', 'review'],'move' => ['scheduled'],'stop' => ['running', 'queued'],'retry' => ['issues'],'delete' => ['draft'],default => []
                });
                $c->revision++;
                if ($action === 'delete') {
                    $c->logEvent('Удалена');
                    $c->delete();

                    return;
                }
                if ($action === 'edit') {
                    $c->items()->delete();
                    $c->update(['status' => 'draft', 'starts_at' => null, 'summary' => null, 'reason' => null, 'form' => array_replace($c->form, ['start' => ''])]);
                } elseif ($action === 'move') {
                    if (! $this->start || Delivery::stale($c)) {
                        throw new InvalidArgumentException('Проверьте время и игру');
                    }
                    foreach ($c->items()->where('position', 0)->lazyById(100) as $i) {
                        if ($reason = Delivery::problem($i, Participant::find($i->participant_id))) {
                            throw new InvalidArgumentException($i->label.' · '.$reason);
                        }
                    }
                    $c->update(['starts_at' => $this->time(), 'form' => array_replace($c->form, ['start' => $this->start])]);
                    $c->items()->update(['due' => $c->starts_at]);
                } elseif ($action === 'stop') {
                    Delivery::stop($c, 'Остановлено сотрудником');
                } else {
                    Delivery::retry($c);
                }
                $c->logEvent($action);
            });
            if ($action === 'delete') {
                $this->listing();
            } else {
                $this->openCampaign($this->recordId);
            }
        });
    }

    #[Computed]
    public function samples(): array
    {
        $samples = ['' => ['Демонстрация', $this->audience === 'teams' ? Composer::DEMO : ['{player}' => 'Анна']]];
        foreach (Audience::rows($this->form()) as [$id,$p,$t]) {
            $samples[$id] = [($t ? $t->current_name.' · ' : '').($p?->name ?: '#'.$id), Audience::vars($p, $t, $this->form())];
            if (count($samples) > 50) {
                break;
            }
        }

        return $samples;
    }

    #[Computed]
    public function previews(): array
    {
        $result = [];
        $form = $this->form();
        $vars = $this->sampleVariables();
        foreach (Composer::channels($form) as $ch) {
            try {
                $blocks = Composer::prepare($form, $ch, $vars, Composer::games($form), preview: true);
                $result[$ch] = array_map(fn ($block) => Tracking::preview($block, $this->tracking), $blocks);
            } catch (InvalidArgumentException $e) {
                $result[$ch] = $e->getMessage();
            }
        }

        return $result;
    }

    private function sampleVariables(): array
    {
        return ($this->samples[$this->example] ?? $this->samples[''])[1];
    }

    #[Computed]
    public function markdownWarnings(): array
    {
        $form = $this->form();

        return collect(Composer::channels($form))
            ->mapWithKeys(fn ($ch) => [$ch => MarkdownWarnings::forChannel($form, $ch)])->all();
    }

    #[Computed]
    public function testChats(): array
    {
        $chats = [];
        foreach (Composer::channels($this->form()) as $ch) {
            $binding = config('outreach.tests.'.auth('web')->id().'.'.$ch);
            if (! is_array($binding) || ! isset($binding['id'],$binding['address'])) {
                continue;
            }
            $p = Participant::whereKey($binding['id'])->where('provider', $ch)->where('messenger_id', $binding['address'])->first();
            if ($p?->hasAvailableMessengerChat()) {
                $chats[$ch] = $p;
            }
        }

        return $chats;
    }

    public function testMessage(): void
    {
        abort_unless(in_array($this->step, [2, 3]), 403);
        $this->attempt(function () {
            $this->validateForm();
            $form = $this->form();
            $games = Composer::games($form);
            $vars = $this->sampleVariables();
            $messages = [];
            foreach ($this->testChats as $ch => $p) {
                if ($this->testChannel && $this->testChannel !== $ch) {
                    continue;
                }
                MarkdownWarnings::requireResolved($form, $ch);
                $messages[$ch] = Composer::prepare($form, $ch, $vars, $games);
            }
            foreach ($messages as $ch => $blocks) {
                foreach ($blocks as $block) {
                    if ($this->tracking) {
                        $block = Tracking::apply($block, fn ($slot, $url) => Tracking::testUrl($url));
                    }
                    $result = app(Messenger::class)->campaign($this->testChats[$ch], (string) Str::uuid(), $block);
                    $this->notice .= $ch.' · '.OutreachItem::LABELS[$result['status']].' '.($result['reason'] ?? '').' ';
                    if ($result['status'] !== 'sent') {
                        break;
                    }
                }
            }
        });
    }

    #[Computed]
    public function stats(): array
    {
        $c = $this->record;
        $items = $c->items();
        $totals = [];
        foreach (['person', 'series'] as $field) {
            $groups = (clone $items)->selectRaw("$field, count(*) as n, sum(case when status='sent' then 1 else 0 end) as accepted")->groupBy($field);
            $totals[$field] = DB::query()->fromSub($groups, 'g')->selectRaw('count(*) as total, sum(case when n=accepted then 1 else 0 end) as full_count, sum(case when accepted>0 and accepted<n then 1 else 0 end) as partial_count, sum(case when accepted=0 then 1 else 0 end) as none_count')->first();
        }
        $channels = $items->selectRaw('channel,status,count(*) as n')->groupBy('channel', 'status')->get()->groupBy('channel');
        $links = DB::table('outreach_links')->join('outreach_items', 'outreach_items.id', '=', 'item_id')->where('campaign_id', $c->id)->selectRaw('channel,position,slot,url,sum(hits) as hits,count(distinct case when hits>0 then person end) as visitors')->groupBy('channel', 'position', 'slot', 'url')->get();

        return compact('totals', 'channels', 'links');
    }

    #[Computed]
    public function report()
    {
        return $this->record->items()->when($this->reportStatus, fn ($q, $v) => $q->where('status', $v))->orderBy('id')->paginate(25, pageName: 'itemsPage');
    }
}
