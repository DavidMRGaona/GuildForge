<?php

declare(strict_types=1);

namespace App\Application\Authorization\Contracts;

/**
 * What the module keeping the members register implements (core#1017): how many association
 * members the register holds now, with or without an account on the site. Only one module may
 * provide it; with none, the core counts the holders of the association member role.
 *
 * Consumers never call a provider: they ask AssociationMemberCountInterface, which checks the
 * answer and fails closed. The member history (core#1022) is a sibling provider interface,
 * AssociationMemberHistoryProviderInterface, which the same module should offer.
 */
interface AssociationMemberCountProviderInterface
{
    /**
     * The members now, by the same rule the module uses to tell who is a member today, counted in
     * one query. Throw when it cannot be read: never answer 0 for that. Never read the signed-in
     * user, the session or the request: it is asked from queued jobs too.
     *
     * @return int<0, max>
     */
    public function currentCount(): int;
}
