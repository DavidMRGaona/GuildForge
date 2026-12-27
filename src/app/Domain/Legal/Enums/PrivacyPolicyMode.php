<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

use App\Domain\Legal\Text\LegalTextFingerprint;

/**
 * How a site carries its privacy policy (core#1286): put together by the code from the modules it has, or a text
 * of the association's own.
 */
enum PrivacyPolicyMode: string
{
    case Assembled = 'assembled';

    case Own = 'own';

    /**
     * The mode a site is in. With nothing chosen (or a value this version does not know), its own text when it has
     * one, so a site that wrote its policy before there were modes stays as it was, and the assembled one otherwise.
     */
    public static function of(?string $stored, string $ownText): self
    {
        return self::tryFrom((string) $stored) ?? (LegalTextFingerprint::blank($ownText) ? self::Assembled : self::Own);
    }

    /**
     * Whose text the page shows in this mode.
     */
    public function kind(): LegalTextKind
    {
        return $this === self::Own ? LegalTextKind::Own : LegalTextKind::Assembled;
    }
}
