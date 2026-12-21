<?php

declare(strict_types=1);

namespace App\Domain\Authorization\Enums;

/**
 * Where a count of association members comes from (core#1017), so whoever shows it can say so.
 */
enum AssociationMemberCountSource: string
{
    /** The members register a module keeps (LO 1/2002, art. 14.1): members with or without an account */
    case Register = 'register';

    /** The holders of the association member role: only members with an account */
    case Role = 'role';
}
