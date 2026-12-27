<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Templates;

use App\Domain\Legal\Text\LegalTextDiff;
use App\Domain\Legal\Text\LegalTextTargets;

/**
 * Which template each legal page has and every version it has had (core#1307). Each template lists the fingerprints of
 * the words of its versions, the last one being the text of now: that is what tells which one a stored text is, though
 * nobody noted it, and what fails a test when the words change with no new version.
 */
final class LegalTemplateCatalog
{
    /** @var array<string, class-string<LegalNoticeTemplate|CookiePolicyTemplate|TermsTemplate>> by page slug */
    private const array TEMPLATES = [
        'aviso-legal' => LegalNoticeTemplate::class,
        'politica-de-cookies' => CookiePolicyTemplate::class,
        'terminos-y-condiciones' => TermsTemplate::class,
    ];

    /**
     * @return list<string>
     */
    public static function pages(): array
    {
        return array_keys(self::TEMPLATES);
    }

    public static function content(string $page): ?string
    {
        $template = self::TEMPLATES[$page] ?? null;

        return $template === null ? null : $template::content();
    }

    /**
     * @return array<int, string> the fingerprint of the words of each version
     */
    public static function versions(string $page): array
    {
        $template = self::TEMPLATES[$page] ?? null;

        return $template === null ? [] : $template::VERSIONS;
    }

    /** The version of the text of now, 0 for a page with no template */
    public static function version(string $page): int
    {
        return (int) array_key_last(self::versions($page));
    }

    /**
     * The version a text has the words of, whatever the way its HTML is written. Null when it is none of them.
     */
    public static function versionOf(string $page, string $html): ?int
    {
        $version = array_search(self::fingerprint($html), self::versions($page), true);

        return $version === false ? null : $version;
    }

    /**
     * Whether a text leads to and shows the same as the template of now, words apart. No version has had links nor images
     * yet, so it holds for the earlier ones too.
     */
    public static function sameTargets(string $page, string $html): bool
    {
        return LegalTextTargets::of($html) === LegalTextTargets::of((string) self::content($page));
    }

    public static function fingerprint(string $html): string
    {
        return hash('sha256', implode("\n", LegalTextDiff::blocks($html)));
    }
}
