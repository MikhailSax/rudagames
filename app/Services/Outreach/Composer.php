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
        $path = rawurldecode(rawurldecode(parse_url($url, PHP_URL_PATH) ?: '/'));
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) || parse_url($url, PHP_URL_USER) !== null || preg_match('~(?:^|/)admin(?:/|$)|[\\\\\x00-\x1f]~i', $path) || strlen($url) > 2048) {
            throw new InvalidArgumentException('Нужна публичная ссылка HTTP(S)');
        }

        return $url;
    }

    private static function length(string $s): int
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

    public static function prepare(array $form, string $ch, array $vars, array $games): array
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
                $text = '';
                $entities = [];
                $buttons = [];
                $visibleLinks = [];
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
                foreach ($b['doc']['content'] ?? [] as $j => $p) {
                    if ($p['type'] !== 'paragraph') {
                        throw new InvalidArgumentException('Поддерживаются только абзацы');
                    }
                    if ($j) {
                        $text .= "\n";
                    }
                    foreach ($p['content'] ?? [] as $node) {
                        if ($node['type'] === 'hardBreak') {
                            $text .= "\n";

                            continue;
                        }
                        if ($node['type'] !== 'text') {
                            throw new InvalidArgumentException('Неизвестный элемент текста');
                        }
                        $part = self::replace($node['text'], $vars);
                        $offset = self::length($text);
                        $text .= $part;
                        foreach ($node['marks'] ?? [] as $mark) {
                            $kind = match ($mark['type']) {
                                'bold','italic','underline' => $mark['type'],'strike' => 'strikethrough','link' => 'text_link',default => throw new InvalidArgumentException('Неизвестное оформление')
                            };
                            $entity = ['type' => $kind, 'offset' => $offset, 'length' => self::length($part)];
                            if ($kind === 'text_link') {
                                $entity['url'] = self::url($mark['attrs']['href'] ?? '');
                            }
                            if ($ch === 'vk') {
                                if (empty($form['plainVk'])) {
                                    throw new InvalidArgumentException('Подтвердите обычный текст VK с видимыми ссылками или измените версию');
                                }
                                if (isset($entity['url'])) {
                                    $text .= ' (';
                                    $visibleLinks[] = ['byte' => strlen($text), 'url' => $entity['url']];
                                    $text .= $entity['url'].')';
                                }
                            } else {
                                $entities[] = $entity;
                            }
                        }
                    }
                }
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
                    $size += max(0, self::length(route('outreach.link', str_repeat('a', 48))) - self::length($link['url']));
                }
            }
            if ($size > ($block['type'] !== 'text' ? $captionLimit : $textLimit) || count($block['entities']) > 100) {
                throw new InvalidArgumentException($ch.' · сообщение '.($i + 1).' · разделите на несколько блоков');
            }
        }

        return $result;
    }
}
