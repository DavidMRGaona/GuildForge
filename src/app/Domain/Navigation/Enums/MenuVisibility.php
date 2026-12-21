<?php

declare(strict_types=1);

namespace App\Domain\Navigation\Enums;

enum MenuVisibility: string
{
    case Public = 'public';
    case Authenticated = 'authenticated';
    case Guests = 'guests';
    /** Signed-in association members (core#1016), who need not verify their email */
    case Members = 'members';
    case Permission = 'permission';
}
