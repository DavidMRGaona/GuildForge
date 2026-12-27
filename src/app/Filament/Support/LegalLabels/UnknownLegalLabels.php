<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalLabels;

use App\Domain\Legal\Enums\LegalEntityLabel;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Legal\Enums\SiteLabel;
use App\Domain\Legal\Enums\UsageStatisticsLabel;

/**
 * The labels written in a legal text that nothing fills in (core#1286): a name nobody knows, or a known one written in a
 * way the page does not read (the data of the association take no spaces or capitals, and none may be split by a format).
 * The page shows them as they are written, so whoever writes is told.
 */
final readonly class UnknownLegalLabels
{
    /** Where the format changes inside a line: it splits a label the page would otherwise read */
    private const string SPLIT = "\x01";

    /**
     * @param  mixed  $text  what an editor holds: its document, or HTML
     * @return list<string> as written, once each
     */
    public function in(mixed $text): array
    {
        preg_match_all('/\{\{([^{}]*)\}\}/u', self::flatten($text), $found, PREG_SET_ORDER);
        $unknown = [];

        foreach ($found as [$written, $name]) {
            if (! $this->isKnown($written, $name)) {
                $unknown[] = str_replace(self::SPLIT, '', $written);
            }
        }

        return array_values(array_unique($unknown));
    }

    /**
     * The words an editor holds, without its format.
     *
     * @param  string  $between  what goes where the format changes: a blank keeps two paragraphs apart
     */
    public static function textOf(mixed $text, string $between = ''): string
    {
        return trim(str_replace(self::SPLIT, $between, self::flatten($text)));
    }

    private function isKnown(string $written, string $name): bool
    {
        foreach (LegalEntityLabel::cases() as $label) {
            if ($label->token() === $written) {
                return true;
            }
        }

        $name = (string) preg_replace('/^[\s\x{00A0}\x01]+|[\s\x{00A0}\x01]+$/u', '', $name);

        return RetentionLabel::fromName($name) instanceof RetentionLabel
            || SiteLabel::fromName($name) instanceof SiteLabel
            || UsageStatisticsLabel::tryFrom(strtolower($name)) instanceof UsageStatisticsLabel;
    }

    private static function flatten(mixed $node): string
    {
        if (is_string($node)) {
            return html_entity_decode((string) preg_replace('/<[^>]*>/', self::SPLIT, $node), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        if (! is_array($node)) {
            return '';
        }

        if (is_string($node['text'] ?? null)) {
            return $node['text'];
        }

        return implode(self::SPLIT, array_map(self::flatten(...), is_array($node['content'] ?? null) ? $node['content'] : []));
    }
}
