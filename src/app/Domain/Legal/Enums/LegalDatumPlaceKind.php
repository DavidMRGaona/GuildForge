<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Where a legal text says a datum (core#1286), which decides what covering it does there.
 */
enum LegalDatumPlaceKind: string
{
    /** In what is read: the datum is replaced by the mark */
    case Text = 'text';

    /** In the address of a link: the link loses its whole address and keeps its text */
    case Link = 'link';

    /** In a title or an alternative text: the datum is replaced by the mark */
    case Hint = 'hint';

    /** In a comment of the HTML, which nobody sees: the datum is replaced by the mark */
    case Comment = 'comment';

    /** In an image address, a script, a data attribute or a label `{{like_this}}`: covering it would break the text */
    case Unsafe = 'unsafe';

    public function canBeCovered(): bool
    {
        return $this !== self::Unsafe;
    }
}
