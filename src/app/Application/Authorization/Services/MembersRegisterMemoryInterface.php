<?php

declare(strict_types=1);

namespace App\Application\Authorization\Services;

/**
 * Whether a module once kept a members register here (core#1260). When it stops running, only the association
 * member role is left to tell who is a member, and a member without it would pass for somebody who is not: what
 * cannot be undone waits for the register, or for the administration to say that there is none any more.
 */
interface MembersRegisterMemoryInterface
{
    /** Writes down that there is one, while a module offers it: its history or only its count */
    public function remember(): void;

    /** There was one and no module offers it now */
    public function isMissing(): bool;

    /**
     * The administration says that the site keeps none any more: from then on only the role tells, until a
     * module offers one again.
     *
     * @return bool false when nothing was missing, and then nothing changes
     */
    public function retire(string $actorId): bool;
}
