<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

use App\Application\Analytics\DTOs\UsageActorDTO;

/**
 * Records usage events on the server (core#943). An event leaves after the transaction commits,
 * queued and in batches; nothing on a rollback, while impersonating, inside the impersonation's
 * safety net, when the request asked not to be tracked or while analytics is off. Undeclared
 * events never leave and undeclared properties are dropped. Never throws.
 */
interface UsagePublisherInterface
{
    /**
     * @param  string  $name  a declared event, `<module>.<thing>.<verb>`
     * @param  array<string, mixed>  $properties  declared properties only; anything else is dropped
     * @param  UsageActorDTO|null  $actor  who it is recorded for, as captured with currentActor()
     *                                     when the work was queued; null: the current request, or
     *                                     the system without one
     */
    public function record(string $name, array $properties = [], ?UsageActorDTO $actor = null): void;

    /**
     * Who the current request is, to hand to a queued job that will record events later. Outside
     * a request, the system.
     */
    public function currentActor(): UsageActorDTO;
}
