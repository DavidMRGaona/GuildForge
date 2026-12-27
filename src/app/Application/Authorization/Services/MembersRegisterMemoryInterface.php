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
     * module offers one again. The warnings of accounts nobody uses given until then no longer count.
     *
     * @return bool false when a module offers one now, and then nothing changes; true also when somebody else
     *              had already said it
     */
    public function retire(string $actorId): bool;
}
