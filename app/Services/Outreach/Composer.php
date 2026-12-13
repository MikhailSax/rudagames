<?php

namespace App\Services\Outreach;

use App\Models\Game;
use InvalidArgumentException;

class Composer
{
    public const LIMITS = ['telegram' => [4096, 1024, 8, 8, 64], 'vk' => [4096, 1024, 5, 5, 40]];

    public const DEMO = ['{team}' => 'Кот_и [Ёж] 🎲', '{name}' => 'Кот_и [Ёж] 🎲', '{captain}' => 'Анна', '{player}' => 'Анна', '{last_game}' => 'Квиз', '{games_count}' => '3'];

    public static function games(array $form): array
    {
        $ids = [$form['gameId'] ?? null];
        foreach (self::channels($form) as $ch) {
            foreach (self::blocks($form, $ch) as $block) {
                foreach ($block['buttons'] ?? [] as $button) {
                    if (preg_match('/^game:(\d+)$/D', $button['url'] ?? '', $m)) {
                        $ids[] = $m[1];
                    }
                }
            }
        }
        $result = [];
        foreach (array_unique(array_filter($ids)) as $id) {
            $g = Game::find($id);
            if (! $g?->isOpenForRegistration() || ! config('games.registration_enabled')) {
                throw new InvalidArgumentException('Игра недоступна для записи');
            }
            $result[$id] = ['{game}' => $g->name, '{date}' => $g->localStart()->format('d.m.Y'), '{time}' => $g->localStart()->format('H:i'), '{venue}' => $g->venueName(), '{price}' => $g->cost, '{registration_link}' => route('games.show', $g)];
        }

        return $result;
    }

    public static function channels(array $form): array
    {
        return $form['channel'] ? [$form['channel']] : ['telegram', 'vk'];
    }

    public static function blocks(array $form, string $ch): array
    {
        return $form['versions'][$ch] ?? $form['versions']['common'];
    }

    public static function url(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower(rtrim(trim($parts['host'] ?? '', '[]'), '.'));
        $path = rawurldecode(rawurldecode($parts['path'] ?? '/'));
        $isIp = filter_var($host, FILTER_VALIDATE_IP);
        if (! filter_var($url, FILTER_VALIDATE_URL)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user'])
            || preg_match('~[\\\\\x00-\x20]~', $url)
            || preg_match('~(?:^|/)admin(?:/|$)|[\\\\\x00-\x1f]~i', $path)
            || strlen($url) > 2048
            || ($isIp
                ? (! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) || preg_match('/^(?:ff|::ffff:)/i', $host) || (int) $host >= 224 && ! str_contains($host, ':'))
                : (! str_contains($host, '.') || preg_match('/(?:^|\.)(?:localhost|local|internal|intranet|lan|home|test|invalid|example|0x[0-9a-f]+|[0-9]+)$/i', $host)))) {
            throw new InvalidArgumentException('Нужна публичная ссылка HTTP(S)');
        }

        return $url;
    }

    public static function length(string $s): int
    {
        return strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')) / 2;
    }

    private static function replace(string $text, array $vars): string
    {
        return preg_replace_callback('/\{[^{}\r\n]+\}/u', function ($m) use ($vars) {
            if (trim((string) ($vars[$m[0]] ?? '')) === '') {
                throw new InvalidArgumentException('Нет значения '.$m[0]);
            }

            return (string) $vars[$m[0]];
        }, $text);
    }

    private static function runs(array $doc, array $vars): iterable
    {
        foreach ($doc['content'] ?? [] as $index => $paragraph) {
            if ($paragraph['type'] !== 'paragraph') {
                throw new InvalidArgumentException('Поддерживаются только абзацы');
            }
            if ($index) {
                yield ["\n", []];
            }
            foreach ($paragraph['content'] ?? [] as $node) {
                if ($node['type'] === 'hardBreak') {
                    yield ["\n", []];

                    continue;
                }
                if ($node['type'] !== 'text') {
                    throw new InvalidArgumentException('Неизвестный элемент текста');
                }
                $marks = [];
                foreach ($node['marks'] ?? [] as $mark) {
                    $kind = match ($mark['type']) {
                        'bold', 'italic', 'underline' => $mark['type'],
                        'strike' => 'strikethrough',
                        'link' => 'text_link',
                        MarkdownWarnings::LITERAL => null,
                        default => throw new InvalidArgumentException('Неизвестное оформление'),
                    };
                    if ($kind === 'text_link') {
                        if (isset($marks[$kind])) {
                            throw new InvalidArgumentException('Вложенные ссылки недопустимы');
                        }
                        $marks[$kind] = ['type' => $kind, 'url' => self::url($mark['attrs']['href'] ?? '')];
                    } elseif ($kind !== null) {
                        $marks[$kind] = ['type' => $kind];
                    }
                }
                yield [self::replace($node['text'], $vars), $marks];
            }
        }
    }

    private static function formatEntities(array $entities): array
    {
        if (count($entities) > 100) {
            return $entities;
        }
        // Telegram allows nesting but rejects crossing ranges. Preserve complete links
        // and split a lower-priority style only at a boundary it crosses.
        $priority = array_flip(['text_link', 'bold', 'italic', 'underline', 'strikethrough']);
        usort($entities, fn ($a, $b) => $priority[$a['type']] <=> $priority[$b['type']]);
        $result = [];
        foreach ($entities as $entity) {
            $start = $entity['offset'];
            $end = $start + $entity['length'];
            $points = [$start, $end];
            foreach ($result as $earlier) {
                $left = $earlier['offset'];
                $right = $left + $earlier['length'];
                if ($start < $left && $left < $end && $end < $right) {
                    $points[] = $left;
                } elseif ($left < $start && $start < $right && $right < $end) {
                    $points[] = $right;
                }
            }
            $points = array_values(array_unique($points));
            sort($points);
            foreach (array_slice($points, 1) as $index => $point) {
                $result[] = array_replace($entity, ['offset' => $points[$index], 'length' => $point - $points[$index]]);
            }
        }
        usort($result, fn ($a, $b) => [$a['offset'], -$a['length'], -$priority[$a['type']]] <=> [$b['offset'], -$b['length'], -$priority[$b['type']]]);

        return $result;
    }

    private static function message(array $form, array $doc, string $ch, array $vars, bool $preview): array
    {
        $text = '';
        $entities = [];
        $visibleLinks = [];
        $active = [];
        $starts = [];
        $offset = 0;
        $vkUrl = null;
        $appendVkUrl = function () use (&$text, &$visibleLinks, &$vkUrl) {
            if ($vkUrl !== null) {
                $text .= ' (';
                $visibleLinks[] = ['byte' => strlen($text), 'url' => $vkUrl];
                $text .= $vkUrl.')';
            }
        };
        $changeEntities = function (array $next) use (&$active, &$starts, &$entities, &$offset) {
            foreach ($active as $type => $entity) {
                if (($next[$type] ?? null) === $entity) {
                    continue;
                }
                if ($offset > $starts[$type]) {
                    $entities[] = $entity + ['offset' => $starts[$type], 'length' => $offset - $starts[$type]];
                }
                unset($starts[$type]);
            }
            foreach ($next as $type => $entity) {
                $starts[$type] ??= $offset;
            }
            $active = $next;
        };

        foreach (self::runs($doc, $vars) as [$part, $marks]) {
            if ($ch === 'vk') {
                if ($marks && ! $preview && empty($form['plainVk'])) {
                    throw new InvalidArgumentException('Подтвердите обычный текст VK с видимыми ссылками или измените версию');
                }
                $url = $marks['text_link']['url'] ?? null;
                if ($url !== $vkUrl) {
                    $appendVkUrl();
                    $vkUrl = $url;
                }
            } else {
                $changeEntities($marks);
            }
            $text .= $part;
            $offset += self::length($part);
        }
        $appendVkUrl();
        $changeEntities([]);

        return [$text, self::formatEntities($entities), $visibleLinks];
    }

    public static function prepare(array $form, string $ch, array $vars, array $games, bool $preview = false): array
    {
        $vars += ($games[$form['gameId'] ?? ''] ?? []);
        $blocks = self::blocks($form, $ch);
        if (! $blocks) {
            throw new InvalidArgumentException('Добавьте сообщение');
        }
        $result = [];
        [$textLimit,$captionLimit,$rows,$cols,$labelLimit] = self::LIMITS[$ch];
        foreach ($blocks as $i => $b) {
            try {
                $buttons = [];
                $type = $b['type'];
                $vkVideo = null;
                if ($type === 'video' && $ch === 'telegram' && isset($b['start'],$b['end']) && ((float) $b['start'] !== (float) ($b['appliedStart'] ?? 0) || (float) $b['end'] !== (float) ($b['appliedEnd'] ?? $b['duration']))) {
                    throw new InvalidArgumentException('Примените обрезку или верните весь ролик');
                }
                if ($ch === 'vk' && $type === 'video') {
                    $vkVideo = $b['vkVideo'] ?? '';
                    if (! preg_match('/^video-'.preg_quote((string) config('services.participant_notifications.vk.group_id'), '/').'_[1-9][0-9]*$/D', $vkVideo)) {
                        throw new InvalidArgumentException('Укажите ID загруженного видео сообщества VK');
                    }
                    $file = null;
                } else {
                    $file = $type === 'text' ? null : Media::check($b['file'] ?? '', $type);
                }
                [$text, $entities, $visibleLinks] = self::message($form, $b['doc'], $ch, $vars, $preview);
                if ($type === 'text' && trim($text) === '') {
                    throw new InvalidArgumentException('Введите текст');
                }
                foreach ($b['buttons'] ?? [] as $k => $btn) {
                    $row = (int) $btn['row'];
                    $label = trim($btn['label']);
                    $url = $btn['url'];
                    if ($url === 'schedule') {
                        $url = route('home');
                    } elseif (str_starts_with($url, 'game:')) {
                        $url = $games[substr($url, 5)]['{registration_link}'] ?? '';
                    } elseif ($url === '{registration_link}') {
                        $url = self::replace($url, $vars);
                    }
                    try {
                        if ($label === '' || mb_strlen($label) > $labelLimit || $row < 1 || $row > $rows || count($buttons[$row] ?? []) >= $cols || ($ch === 'vk' && $k >= 10)) {
                            throw new InvalidArgumentException('Проверьте подпись и раскладку');
                        }
                        $buttons[$row][] = ['text' => $label, 'url' => self::url($url)];
                    } catch (InvalidArgumentException $e) {
                        throw new InvalidArgumentException('Кнопка '.($k + 1).' · '.$e->getMessage());
                    }
                }
                ksort($buttons);
                $buttons = array_values($buttons);
                $result[] = compact('type', 'text', 'entities', 'buttons', 'file', 'vkVideo', 'visibleLinks');
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException($ch.' · сообщение '.($i + 1).' · '.$e->getMessage());
            }
        }
        if (isset($vars['{team}']) && ! str_contains(implode("\n", array_column($result, 'text')), $vars['{team}'])) {
            $prefix = '«'.$vars['{team}']."»\n";
            $result[0]['text'] = $prefix.$result[0]['text'];
            foreach ($result[0]['visibleLinks'] as &$link) {
                $link['byte'] += strlen($prefix);
            }
            foreach ($result[0]['entities'] as &$e) {
                $e['offset'] += self::length($prefix);
            }
        }
        foreach ($result as $i => $block) {
            $size = self::length($block['text']);
            if ($form['tracking'] ?? false) {
                foreach ($block['visibleLinks'] as $link) {
                    $size += self::length(Tracking::placeholder()) - self::length($link['url']);
                }
            }
            $limit = $block['type'] === 'text' ? $textLimit : $captionLimit;
            if ($size > $limit || count($block['entities']) > 100) {
                $reason = $size > $limit ? 'длина '.$size.' при лимите '.$limit : 'диапазонов оформления '.count($block['entities']).' при лимите 100';
                throw new InvalidArgumentException($ch.' · сообщение '.($i + 1).' · '.$reason.'. Разделите на несколько блоков.');
            }
        }

        return $result;
    }
}
