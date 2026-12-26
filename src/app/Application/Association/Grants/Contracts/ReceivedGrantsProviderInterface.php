<?php

declare(strict_types=1);

namespace App\Application\Association\Grants\Contracts;

use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;

/**
 * What the module that keeps the grants the association receives implements (core#1026), returned
 * from `ModuleServiceProvider::registerReceivedGrantsProvider()`. One module offers it at most: with
 * two, neither counts, since the same money would be told twice. Consumers never call it: they read
 * ReceivedGrantsInterface.
 *
 * It answers the same for everybody (never reads the signed-in user, the session or the request).
 */
interface ReceivedGrantsProviderInterface
{
    /**
     * Every grant somebody awarded, whatever its date, as it is now; an empty list when there are
     * none. Once justified or closed it goes on in the list for good: one that is not there any more
     * reads as withdrawn. Only one still asked for or rejected is left out.
     *
     * @return list<ReceivedGrantDTO>
     */
    public function receivedGrants(): array;
}
