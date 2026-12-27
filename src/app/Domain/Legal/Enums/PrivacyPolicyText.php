<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * The texts a site keeps of its privacy policy (core#1286), whichever its mode shows.
 */
enum PrivacyPolicyText: string
{
    /** The association's own, written in its editor */
    case Own = 'own';

    /** The last assembled policy that was applied: nobody edits it */
    case Applied = 'applied';

    /** The section the association adds at the end of the assembled one, written in its editor */
    case Addendum = 'addendum';
}
