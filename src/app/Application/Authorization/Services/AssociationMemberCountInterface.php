<?php

declare(strict_types=1);

namespace App\Application\Authorization\Services;

use App\Application\Authorization\DTOs\AssociationMemberCountDTO;
use App\Domain\Authorization\Exceptions\AssociationMemberCountUnavailableException;

/**
 * How many association members there are now (core#1017), the one figure every module shows (the
 * transparency portal, the activity report), so they never disagree. Kept apart from
 * AssociationMembershipServiceInterface, whose test doubles modules implement.
 *
 * With a provider registered (AssociationMemberCountProviderInterface: the members register),
 * its figure, members without an account included. Without one, the holders of the association
 * member role by the active-role rules, leaving out deactivated, anonymized and bot accounts.
 * The member history (core#1022) will come in a sibling interface, so this one never changes.
 */
interface AssociationMemberCountInterface
{
    /**
     * @throws AssociationMemberCountUnavailableException when it cannot be told (the provider
     *                                                    failed, or the roles could not be read):
     *                                                    hide the figure, never show a 0
     */
    public function current(): AssociationMemberCountDTO;
}
