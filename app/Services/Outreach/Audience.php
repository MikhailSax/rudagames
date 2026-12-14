<?php

namespace App\Services\Outreach;

use App\Models\Game;
use App\Models\Participant;
use App\Models\Team;
use App\Services\ClientCommunications\ClientOutbox;
use App\Services\ParticipantAuth\Provider;
use App\Services\RegistrationNotifications\Messenger;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

class Audience
{
    public static function teams(array $form): Builder
    {
        $query = Team::query()->active()->with('captainParticipant')
            ->when($form['lifecycleFilter'] !== '', fn (Builder $query) => $query->where('lifecycle_stage', $form['lifecycleFilter']))
            ->when($form['activityFilter'] !== '', fn (Builder $query) => $query->where('activity_status', $form['activityFilter']))
            ->when($form['favoriteProductFilter'] !== '', fn (Builder $query) => $query->where('favorite_product_id', $form['favoriteProductFilter']));

        if ($form['selectedGameIds'] === []) {
            return $query;
        }

        $games = Game::query()->notDeleted()->past()->whereNull('cancelled_at')->whereKey($form['selectedGameIds'])->select('id');
        $attended = fn (Builder $participations) => $participations->whereIn('game_id', $games)->where('players_count', '>', 0);

        return $form['gameMatch'] === 'all'
            ? $query->whereHas('participations', $attended, '=', count($form['selectedGameIds']))
            : $query->whereHas('participations', $attended);
    }

    public static function people(array $form, string $search = '')
    {
        return Participant::query()->selectRaw('coalesce(player_id, -cast(id as signed)) as person')
            ->when($form['channel'], fn ($q, $channel) => $q->where('provider', $channel))
            ->when($form['audience'] === 'all', fn ($q) => $q->whereNotNull('marketing_consent_at'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%')))
            ->groupBy('person')->orderBy('person');
    }

    public static function issues(?Participant $p, string $channel): array
    {
        if (! $p) {
            return ['Нет связанного аккаунта'];
        }
        $reasons = [];
        if ($channel && $channel !== $p->provider->value) {
            $reasons[] = 'Другой канал';
        }
        if (! $p->marketing_consent_at) {
            $reasons[] = 'Клиент не подписан на рассылку';
        }
        if (! $p->hasAvailableMessengerChat()) {
            $reasons[] = 'Нет доступного чата';
        }
        if ($reason = app(ClientOutbox::class)->problem($p, 'campaign')) {
            $reasons[] = $reason;
        }

        return array_values(array_unique($reasons));
    }

    public static function accounts(array $ids, array $form): array
    {
        $groups = Participant::where(function ($q) use ($ids) {
            $q->whereIn('player_id', array_filter($ids, fn ($id) => $id > 0))
                ->orWhere(fn ($q) => $q->whereNull('player_id')->whereIn('id', array_map('abs', array_filter($ids, fn ($id) => $id < 0))));
        })->orderByDesc('last_inbound_at')->orderBy('id')->get()->groupBy(fn ($p) => $p->player_id ?: -$p->id);
        $rows = [];
        foreach ($ids as $id) {
            $list = $groups->get($id, collect());
            if ($form['channel']) {
                $list = $list->filter(fn ($p) => $p->provider->value === $form['channel']);
            }
            $valid = $list->filter(fn ($p) => ! self::issues($p, $form['channel']));
            $p = ! empty($form['choices'][$id]) ? $list->firstWhere('id', $form['choices'][$id]) : ($valid->first() ?? $list->first());
            $rows[$id] = [$p, $valid, self::issues($p, $form['channel'])];
        }

        return $rows;
    }

    public static function rows(array $form): iterable
    {
        $seen = [];
        if ($form['audience'] === 'teams') {
            foreach (array_chunk($form['selected'], 200, true) as $batch) {
                $teams = self::teams($form)->whereKey(array_keys($batch))->get()->keyBy('id');
                foreach ($batch as $id => $captain) {
                    $t = $teams->get($id);
                    $p = $t?->captainParticipant;
                    $errors = self::issues($p, $form['channel']);
                    if (! $t || $captain !== $p?->id) {
                        $errors[] = 'Команда или капитан изменились';
                    }
                    yield [$id, $p, $t, $errors];
                }
            }

            return;
        }
        $ids = $form['everyone'] ? self::people($form)->lazy(200)->map(fn ($r) => (int) $r->person)->reject(fn ($id) => isset($form['exceptions'][$id])) : collect(array_keys($form['players']));
        foreach ($ids->chunk(200) as $chunk) {
            foreach (self::accounts($chunk->all(), $form) as $id => [$p,,$errors]) {
                if ($p && ! $errors) {
                    $key = $p->provider->value.':'.$p->messenger_id;
                    if (isset($seen[$key])) {
                        $errors[] = 'Повтор адреса';
                    }
                    $seen[$key] = true;
                }
                yield [$id, $p, null, $errors];
            }
        }
    }

    public static function vars(?Participant $p, ?Team $team, array $form): array
    {
        $vars = ['{player}' => $p?->name];
        if ($team) {
            $vars += ['{team}' => $team->current_name, '{name}' => $team->current_name, '{captain}' => $p?->name];
            if (preg_match('/\{(last_game|games_count)\}/', json_encode($form['versions']))) {
                $games = Game::notDeleted()->past()->whereNull('cancelled_at')->whereHas('participations', fn ($q) => $q->where('team_id', $team->id)->where('players_count', '>', 0))->orderByDesc('played_at')->pluck('name');
                $vars += ['{games_count}' => $games->count(), '{last_game}' => $games->first()];
            }
        }

        return $vars;
    }

    public static function recipientCount(array $form): int
    {
        $people = [];
        foreach (self::rows($form) as [,$participant,,$issues]) {
            if ($participant && $issues === []) {
                $people[$participant->player_id ?: -$participant->id] = true;
            }
        }

        return count($people);
    }

    public static function plan(array $form, ?callable $save = null): array
    {
        $people = [];
        $errors = [];
        $excluded = [];
        $count = 0;
        $messages = 0;
        $series = ['telegram' => 0, 'vk' => 0];
        $hash = hash_init('sha256');
        hash_update($hash, json_encode($form));
        foreach (Composer::channels($form) as $ch) {
            if (! app(Messenger::class)->configured(Provider::from($ch))) {
                $errors[] = $ch.' · канал не настроен';
            }
            array_push($errors, ...MarkdownWarnings::forChannel($form, $ch));
        }
        $games = Composer::games($form);
        hash_update($hash, json_encode($games));
        foreach (self::rows($form) as [$key,$p,$t,$issues]) {
            $count++;
            $label = ($t ? $t->current_name.' · ' : '').($p?->name ?: '#'.$key);
            hash_update($hash, json_encode([$key, $p?->id, $p?->messenger_id, $p?->player_id, $p?->provider, $issues, $label]));
            if ($issues) {
                $excluded[] = ['label' => $label, 'reasons' => $issues];

                continue;
            }
            $ch = $p->provider->value;
            $person = $p->player_id ?: -$p->id;
            try {
                $blocks = Composer::prepare($form, $ch, self::vars($p, $t, $form), $games);
            } catch (InvalidArgumentException $e) {
                $errors[] = $label.' · '.$e->getMessage();

                continue;
            }
            hash_update($hash, json_encode($blocks));
            $people[$person] = true;
            $series[$ch]++;
            $messages += count($blocks);
            if ($save && ! $errors) {
                $save(['series' => (string) $key, 'label' => $label, 'person' => (string) $person, 'participant_id' => $p->id, 'team_id' => $t?->id, 'channel' => $ch, 'address' => $p->messenger_id], $blocks);
            }
        }
        if (! $messages) {
            $errors[] = 'Нет доступных получателей';
        }

        return compact('series', 'messages', 'errors', 'count', 'excluded', 'games') + ['people' => count($people), 'hash' => hash_final($hash)];
    }
}
