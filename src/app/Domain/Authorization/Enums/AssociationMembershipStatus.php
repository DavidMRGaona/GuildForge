<?php

declare(strict_types=1);

namespace App\Domain\Authorization\Enums;

/**
 * Whether an account was an association member on a day (core#1022). Unknown is an answer of its
 * own: never show it, count it or store it as «not a member».
 */
enum AssociationMembershipStatus: string
{
    case Member = 'member';
    case NotMember = 'not_member';
    case Unknown = 'unknown';
}
