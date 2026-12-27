<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * What the text a site keeps is, next to the template the site offers now (core#1307). It only says what is known:
 * a text that matches no template, and whose template nobody noted, is `Unknown`, never an old one.
 */
enum LegalTemplateState: string
{
    /** The site never saved a text: the editor offers the template */
    case NoText = 'no_text';

    /** Somebody saved the page with nothing in it, so the editor is empty */
    case Blank = 'blank';

    /** It says the same as the template of now, with the same links and images */
    case Current = 'current';

    /** It came from the template of now and was changed by hand */
    case CurrentEdited = 'current_edited';

    /** It says the same as an earlier template, with the links and images of a template */
    case Older = 'older';

    /** It came from an earlier template and was changed by hand */
    case OlderEdited = 'older_edited';

    /** It is not the template of now, and nothing says where it came from */
    case Unknown = 'unknown';

    /**
     * Whether there is a template the association has not been told of.
     */
    public function asksForAttention(): bool
    {
        return in_array($this, [self::Older, self::OlderEdited, self::Unknown], true);
    }
}
