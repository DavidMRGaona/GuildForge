<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalPageVersionDTO;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;

/**
 * The history of the legal pages (core#1286). Every text saved with changes is kept with the day, who saved it
 * (an account id only) and how the page showed it, so it can be proved later what a page said on a date.
 * Versions are never deleted by the application.
 */
interface LegalPageVersionsInterface
{
    /**
     * Keeps the version a save makes, when the text changed (the publish switch alone is not a change). Called
     * inside the same transaction that writes the text, so when it cannot write, the change is not saved:
     * it throws. The first time a page changes with no history, the text it had is kept first, as
     * `BeforeHistory`. Refuses while impersonating, in any mode.
     *
     * @return bool whether a version was written
     *
     * @throws LegalHistoryNotWritableException
     */
    public function recordChange(
        string $page,
        LegalPageSnapshotDTO $before,
        LegalPageSnapshotDTO $after,
        ?string $actorId,
        LegalVersionReason $reason = LegalVersionReason::Saved,
        LegalTextKind $kind = LegalTextKind::Own,
    ): bool;

    /**
     * The versions of a page, the newest first.
     *
     * @return list<LegalPageVersionDTO>
     */
    public function forPage(string $page, int $limit = 100): array;
}
