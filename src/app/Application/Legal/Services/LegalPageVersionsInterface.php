<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalPageVersionDTO;
use App\Application\Legal\DTOs\LegalPageVersionTextsDTO;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;

/**
 * The history of the legal pages (core#1286). It exists to prove what a page said on a date, so a version is
 * kept whenever what the page shows, or whether it is published, is not what the last version says: a new text,
 * but also a change of the data of the association or of the switch. Each version keeps the text as written,
 * the page as it showed it, the account id that saved it (an id only) and the moment. Versions are never
 * deleted by the application.
 */
interface LegalPageVersionsInterface
{
    /**
     * Keeps the version a save makes, when what the page shows changed since the last version. Called inside the
     * same transaction that writes the text, so when it cannot write, the change is not saved either: it throws.
     * The first time a page changes with no history, the text it had is kept first, as `BeforeHistory`.
     * `$before` is the page as it was before the save, worked out before anything was written. Refuses while
     * impersonating, in any mode.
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
     * The daily review: what the page shows now against the last version, for the changes nobody saved (a
     * period, the analytics tool, a module, a command that moves images or converts content). A page with no
     * version gets its text as the first one. Writes with no account and the reason `Reviewed`.
     *
     * @return bool whether a version was written
     */
    public function reviewCurrent(string $page, LegalPageSnapshotDTO $current): bool;

    /**
     * The versions of a page, the newest first, without their texts.
     *
     * @return list<LegalPageVersionDTO>
     */
    public function forPage(string $page, int $limit = 100): array;

    /**
     * One version with its two texts, for the screens that open it. Null when there is none.
     */
    public function find(string $id): ?LegalPageVersionTextsDTO;
}
