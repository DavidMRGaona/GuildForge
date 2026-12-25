<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Why a version of a legal page exists (core#1286).
 */
enum LegalVersionReason: string
{
    /** The text the page had before there was a history, kept the first time it changes */
    case BeforeHistory = 'before_history';

    /** Somebody saved the page with a different text */
    case Saved = 'saved';

    /** Somebody took an old version back and saved it */
    case Restored = 'restored';

    /** A policy put together by the code was applied */
    case Applied = 'applied';
}
