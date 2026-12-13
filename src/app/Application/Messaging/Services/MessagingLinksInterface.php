<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * «Enviar un mensaje» links (core#905), for profiles, cards and the forum's author cards.
 */
interface MessagingLinksInterface
{
    /** At most this many accounts per call. */
    public const int MAX_IDS = 100;

    /**
     * `/mensajes/nueva?para=<profile address>` for each account the viewer could open a free
     * conversation with now (the same rule as the recipients), null for the rest: while
     * impersonating, with the setting off, when somebody blocked, or without a profile the viewer
     * may see. One query per call; fails closed (every link null).
     *
     * @param  list<string>  $userIds  at most MAX_IDS
     * @return array<string, string|null> keyed by the ids given
     */
    public function startUrlsFor(Authenticatable $viewer, array $userIds): array;
}
