<?php

namespace App\Services\Outreach;

use Illuminate\Support\Facades\Cache;

class Tracking
{
    public static function placeholder(): string
    {
        return route('outreach.link', str_repeat('0', 48));
    }

    public static function apply(array $payload, callable $track): array
    {
        foreach ($payload['buttons'] as $row => $buttons) {
            foreach ($buttons as $index => $button) {
                $payload['buttons'][$row][$index]['url'] = $track('Кнопка '.($row + 1).'.'.($index + 1), $button['url']);
            }
        }
        foreach ($payload['entities'] as $index => $entity) {
            if (isset($entity['url'])) {
                $payload['entities'][$index]['url'] = $track('Ссылка '.($index + 1), $entity['url']);
            }
        }
        foreach (array_reverse($payload['visibleLinks'], true) as $index => $link) {
            $url = $track('Ссылка '.($index + 1), $link['url']);
            $payload['text'] = substr_replace($payload['text'], $url, $link['byte'], strlen($link['url']));
        }

        return $payload;
    }

    public static function preview(array $payload, bool $tracking): array
    {
        $placeholder = self::placeholder();
        $preview = $tracking ? self::apply($payload, fn () => $placeholder) : $payload;
        // Keep real destinations in preview links. Only the displayed VK address changes.
        $preview['entities'] = $payload['entities'];
        $preview['buttons'] = $payload['buttons'];
        $preview['tracking'] = $tracking && ($preview['buttons'] || $payload['visibleLinks'] || array_filter($payload['entities'], fn ($entity) => isset($entity['url'])));
        $shift = 0;
        foreach ($payload['visibleLinks'] as $link) {
            $length = Composer::length($tracking ? $placeholder : $link['url']);
            $preview['entities'][] = ['type' => 'text_link', 'url' => $link['url'], 'offset' => Composer::length(substr($payload['text'], 0, $link['byte'])) + $shift, 'length' => $length];
            $shift += $length - Composer::length($link['url']);
        }

        return $preview;
    }

    public static function testUrl(string $destination): string
    {
        $token = bin2hex(random_bytes(24));
        Cache::put('outreach-test:'.$token, $destination, now()->addDay());

        return route('outreach.link', $token);
    }

    public static function testDestination(string $token): ?string
    {
        return Cache::get('outreach-test:'.$token);
    }
}
