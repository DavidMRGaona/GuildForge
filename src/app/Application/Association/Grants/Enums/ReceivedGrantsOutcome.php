<?php

declare(strict_types=1);

namespace App\Application\Association\Grants\Enums;

enum ReceivedGrantsOutcome: string
{
    /** The provider answered: the grants are all there are, maybe none */
    case Read = 'read';

    /** No running module keeps grants: it is not installed, or it is disabled or incompatible */
    case NotOffered = 'not_offered';

    /** Some module keeps them, or may, and nobody can tell which there are, not even "none" */
    case Unavailable = 'unavailable';
}
