<?php

namespace App\Services\Outreach;

use InvalidArgumentException;

class MarkdownWarnings
{
    public const LITERAL = 'outreachLiteral';

    public static function forChannel(array $form, string $channel): array
    {
        static $pattern;
        $pattern ??= json_decode(file_get_contents(resource_path('js/outreach-markdown-pattern.json')), true, flags: JSON_THROW_ON_ERROR);
        $warnings = [];
        foreach (Composer::blocks($form, $channel) as $index => $block) {
            foreach ($block['doc']['content'] ?? [] as $paragraph) {
                $text = '';
                $previousMarks = [];
                $finish = function () use (&$text, &$warnings, $pattern, $channel, $index) {
                    preg_match_all(';(*UCP)'.$pattern.';iu', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                    foreach ($matches as $match) {
                        if (! isset($match[1])) {
                            continue;
                        }
                        $offset = mb_strlen(substr($text, 0, $match[1][1]));
                        $start = max(0, $offset - 30);
                        $fragment = mb_substr($text, $start, 140);
                        $fragment = ($start ? '…' : '').$fragment.($start + 140 < mb_strlen($text) ? '…' : '');
                        $warnings[] = $channel.' · сообщение '.($index + 1).' · проверьте Markdown «'.$fragment.'»';
                        break;
                    }
                    $text = '';
                };
                foreach ($paragraph['content'] ?? [] as $node) {
                    $marks = $node['marks'] ?? [];
                    if ($node['type'] !== 'text' || in_array(self::LITERAL, array_column($marks, 'type'), true)) {
                        $finish();

                        continue;
                    }
                    if ($previousMarks !== $marks) {
                        $finish();
                    }
                    $text .= $node['text'];
                    $previousMarks = $marks;
                }
                $finish();
            }
        }

        return $warnings;
    }

    public static function requireResolved(array $form, string $channel): void
    {
        if ($warning = self::forChannel($form, $channel)[0] ?? null) {
            throw new InvalidArgumentException($warning);
        }
    }
}
