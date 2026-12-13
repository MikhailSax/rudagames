<?php

namespace App\Services\Outreach;

use App\Models\Campaign;
use App\Models\ClientMessage;
use App\Models\OutreachItem;
use App\Models\Participant;
use App\Models\Team;
use App\Services\RegistrationNotifications\Messenger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class Delivery
{
    const NEXT = 'Предыдущее сообщение не подтверждено';

    public static function enqueue(Campaign $c, array $row, array $blocks): void
    {
        foreach ($blocks as $pos => $payload) {
            $item = $c->items()->create($row + ['event_key' => "outreach:$c->id:$c->revision:".$row['series'].":$pos", 'position' => $pos, 'payload' => $payload, 'status' => $pos ? 'waiting' : 'pending', 'due' => $c->starts_at]);
            if ($c->form['tracking']) {
                $track = function (string $slot, string $url) use ($item) {
                    $token = bin2hex(random_bytes(24));
                    DB::table('outreach_links')->insert(compact('slot', 'url', 'token') + ['item_id' => $item->id]);

                    return route('outreach.link', $token);
                };
                foreach ($payload['buttons'] as $r => $buttons) {
                    foreach ($buttons as $b => $btn) {
                        $payload['buttons'][$r][$b]['url'] = $track('Кнопка '.($r + 1).'.'.($b + 1), $btn['url']);
                    }
                }
                foreach ($payload['entities'] as $i => $entity) {
                    if (isset($entity['url'])) {
                        $payload['entities'][$i]['url'] = $track('Ссылка '.($i + 1), $entity['url']);
                    }
                }
                foreach (array_reverse($payload['visibleLinks'], true) as $index => $link) {
                    $url = $track('Ссылка '.($index + 1), $link['url']);
                    $payload['text'] = substr_replace($payload['text'], $url, $link['byte'], strlen($link['url']));
                }
                $item->update(['payload' => $payload]);
            }
        }
    }

    public static function stale(Campaign $c): bool
    {
        try {
            return Composer::games($c->form) != $c->summary['games'];
        } catch (InvalidArgumentException) {
            return true;
        }
    }

    public static function stop(Campaign $c, string $reason): void
    {
        $c->update(['status' => 'stopped', 'finished_at' => now('UTC'), 'reason' => $reason]);
        $c->items()->whereIn('status', ['pending', 'waiting'])->update(['status' => 'stopped', 'reason' => $reason]);
        self::syncChat($c);
        $c->logEvent('Остановлена', null, $reason);
    }

    private static function syncChat(Campaign $c): void
    {
        ClientMessage::whereIn('outreach_item_id', $c->items()->where('status', 'stopped')->select('id'))->update(['status' => 'stopped']);
    }

    public static function problem(OutreachItem $i, ?Participant $p): ?string
    {
        if (! $p || (string) $p->messenger_id !== $i->address || (string) ($p->player_id ?: -$p->id) !== $i->person) {
            return 'Аккаунт изменился';
        }
        if ($i->team_id && ! Team::active()->whereKey($i->team_id)->where('captain_participant_id', $p->id)->exists()) {
            return 'Капитан или команда изменились';
        }

        return Audience::issues($p, $i->channel)[0] ?? null;
    }

    public static function retry(Campaign $c): void
    {
        if (self::stale($c)) {
            throw new InvalidArgumentException('Игра изменилась');
        }
        if (! $c->items()->where('status', 'failed')->exists()) {
            throw new InvalidArgumentException('Нет подтверждённых ошибок');
        }
        foreach ($c->items()->where('status', 'failed')->lazyById(100) as $i) {
            if ($reason = self::problem($i, Participant::find($i->participant_id))) {
                throw new InvalidArgumentException($i->label.' · '.$reason);
            }
            if ($i->payload['file']) {
                Media::check(basename($i->payload['file']), $i->payload['type']);
            }
            $i->update(['status' => 'pending', 'reason' => null, 'due' => now('UTC')]);
            ClientMessage::where('outreach_item_id', $i->id)->update(['status' => 'pending']);
            $c->items()->where('series', $i->series)->where('reason', self::NEXT)->update(['status' => 'waiting', 'reason' => null]);
        }
        $c->update(['status' => 'running', 'finished_at' => null]);
        $c->logEvent('Повтор ошибок');
    }

    public function run(): void
    {
        if (! config('outreach.enabled')) {
            return;
        }
        // A stopped campaign may have lost the worker while the last request was in flight.
        foreach (OutreachItem::where('status', 'sending')->where('updated_at', '<', now('UTC')->subMinutes(3))->lazyById(100) as $expired) {
            DB::transaction(function () use ($expired) {
                $c = Campaign::lockForUpdate()->find($expired->campaign_id);
                if ($c && $expired->refresh()->status === 'sending') {
                    $this->finish($c, $expired, ['status' => 'unknown', 'reason' => 'Истекло ожидание ответа']);
                }
            });
        }
        $end = microtime(true) + 18;
        foreach (Campaign::whereIn('status', ['scheduled', 'queued', 'running'])->where('starts_at', '<=', now('UTC'))->lazyById(20) as $campaign) {
            $id = $campaign->id;
            DB::transaction(function () use ($id) {
                $c = Campaign::lockForUpdate()->find($id);
                if (! $c || ! in_array($c->status, ['scheduled', 'queued', 'running']) || $c->starts_at->isFuture()) {
                    return;
                }
                $stale = self::stale($c);
                if ($c->status !== 'running') {
                    if ($stale || $c->starts_at->lt(now('UTC')->subMinutes(15))) {
                        $c->update(['status' => 'review', 'reason' => $stale ? 'Изменилась игра' : 'Опоздание более 15 минут']);

                        return;
                    }
                    $c->update(['status' => 'running']);
                    $c->logEvent('Запуск');
                } elseif ($stale) {
                    self::stop($c, 'Изменилась игра');

                    return;
                }
            });
        }
        // Rotate across campaigns and channels so one large batch cannot delay every scheduled start.
        do {
            $active = false;
            foreach (Campaign::where('status', 'running')->lazyById(50) as $c) {
                foreach (['telegram', 'vk'] as $channel) {
                    if (microtime(true) >= $end) {
                        return;
                    }
                    $item = $c->items()->where('status', 'pending')->where('channel', $channel)->where('due', '<=', now('UTC'))->orderBy('due')->orderBy('id')->first();
                    if (! $item) {
                        continue;
                    }
                    $lock = Cache::lock('outreach-'.$channel, 90);
                    if (! $lock->get()) {
                        continue;
                    }
                    try {
                        $active = $this->deliver($item) || $active;
                        if (! app()->runningUnitTests()) {
                            usleep($channel === 'vk' ? 350000 : 60000);
                        }
                    } finally {
                        $lock->release();
                    }
                }
            }
        } while ($active);
    }

    private function deliver(OutreachItem $item): bool
    {
        $claim = DB::transaction(function () use ($item) {
            $c = Campaign::lockForUpdate()->find($item->campaign_id);
            if ($c?->status !== 'running' || $item->refresh()->status !== 'pending' || $item->due > now('UTC')->toDateTimeString()) {
                return null;
            }
            if (self::stale($c)) {
                self::stop($c, 'Изменилась игра');

                return null;
            }
            $p = Participant::find($item->participant_id);
            if ($reason = self::problem($item, $p)) {
                $this->finish($c, $item, ['status' => 'skipped', 'reason' => $reason]);

                return false;
            }
            if ($item->payload['file']) {
                try {
                    Media::check(basename($item->payload['file']), $item->payload['type']);
                } catch (InvalidArgumentException $e) {
                    $this->finish($c, $item, ['status' => 'failed', 'reason' => $e->getMessage()]);

                    return false;
                }
            }
            $item->update(['status' => 'sending', 'attempts' => $item->attempts + 1]);
            $c->logEvent('Запрос', $item->id);
            // A mirror with no next_attempt_at is never picked up by the legacy sender.
            $chat = ClientMessage::firstOrNew(['event_key' => $item->event_key]);
            $chat->forceFill(['staff_id' => $c->creator?->id, 'outreach_item_id' => $item->id, 'participant_id' => $p->id, 'team_id' => $item->team_id, 'kind' => 'campaign', 'body' => $item->payload['text'], 'occurred_at' => now('UTC'), 'status' => 'processing', 'attempts' => $item->attempts])->save();

            return $p;
        });
        if (! $claim) {
            return $claim === false;
        }
        try {
            $result = app(Messenger::class)->campaign($claim, $item->event_key, $item->payload);
        } catch (Throwable) {
            $result = ['status' => 'unknown', 'reason' => 'Ответ не получен'];
        }
        DB::transaction(function () use ($item, $result, $claim) {
            $c = Campaign::lockForUpdate()->findOrFail($item->campaign_id);
            if ($item->refresh()->status !== 'sending') {
                return;
            }
            if ($result['status'] === 'blocked') {
                Participant::whereKey($claim->id)->where('messenger_id', $item->address)->where('chat_allowed_at', $claim->getRawOriginal('chat_allowed_at'))->where('last_inbound_at', $claim->getRawOriginal('last_inbound_at'))->update(['chat_revoked_at' => now('UTC')]);
            }
            $this->finish($c, $item, $result);
        });

        return true;
    }

    private function finish(Campaign $c, OutreachItem $i, array $result): void
    {
        $status = $result['status'];
        $reason = $result['reason'] ?? null;
        if ($status === 'pending') {
            if ($c->status === 'stopped') {
                $status = 'stopped';
            } elseif ($i->attempts >= 5) {
                $status = $reason === 'vk_connection' ? 'unknown' : 'failed';
            }
        }
        $due = $status === 'pending' ? now('UTC')->addSeconds(max(1, $result['delay'])) : null;
        $i->update(compact('status', 'reason', 'due'));
        $c->logEvent($status, $i->id, $reason ?? (string) ($result['external'] ?? ''));
        ClientMessage::where('outreach_item_id', $i->id)->update(['status' => $status, 'sent_at' => $status === 'sent' ? now('UTC') : null, 'last_error' => $reason ? mb_substr($reason, 0, 64) : null]);
        $rest = $c->items()->where('series', $i->series)->where('status', 'waiting');
        if ($status === 'sent') {
            $rest->where('position', $i->position + 1)->update(['status' => 'pending', 'due' => now('UTC')]);
        } elseif ($status !== 'pending') {
            $rest->update(['status' => 'skipped', 'reason' => self::NEXT]);
        }
        if ($c->status === 'running' && ! $c->items()->whereIn('status',['pending', 'sending', 'waiting'])->exists()) {
            $c->update(['status' => $c->items()->where('status','!=','sent')->exists() ? 'issues' : 'done', 'finished_at' => now('UTC')]);
        }
    }
}
