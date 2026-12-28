<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalPageVersionDTO;
use App\Application\Legal\DTOs\LegalPageVersionTextsDTO;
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
     * `$before` is the page as it was before the save, worked out before anything was written, or null when what
     * it showed could not be read (a label failed): then no baseline nor review is kept, and `Saved` is written when
     * `$after` differs from the last version. When the last
     * version is not what `$before` shows (the page changed by itself since: a period, a module), that is kept
     * first as a `Reviewed` version with no account, so the save is never credited with it, and `Saved` follows
     * only when `$after` differs from `$before`. Each snapshot says whose text it is (`kind`). Refuses while impersonating, in any mode.
     *
     * @return bool whether a version was written
     *
     * @throws LegalHistoryNotWritableException
     */
    public function recordChange(
        string $page,
        ?LegalPageSnapshotDTO $before,
        LegalPageSnapshotDTO $after,
        ?string $actorId,
        LegalVersionReason $reason = LegalVersionReason::Saved,
    ): bool;

    /**
     * Keeps a text a save is about to replace with a restored version or a copy, when no version has it as it was
     * written: it may never have been what the page showed (the privacy policy keeps an own text its mode does not use),
     * and then nothing else would keep it. Called inside the same transaction, so when it cannot write, the text is not
     * replaced either. It is not the latest version for `recordChange()` nor for the review: it says nothing of what the
     * page shows. Call it before `recordChange()`, so the version that takes its place comes after it.
     *
     * @param  bool  $shownNow  the text is what the page shows, with `rendered` filled in when it could be read: nothing is
     *                          written when `recordChange()` is about to keep it itself, as the page's first version or
     *                          as a review
     * @return bool whether a version was written
     *
     * @throws LegalHistoryNotWritableException also while impersonating
     */
    public function keepReplaced(string $page, LegalPageSnapshotDTO $text, ?string $actorId, bool $shownNow = false): bool;

    /**
     * The daily review: what the page shows now against the last version, for the changes nobody saved (a
     * period, the analytics tool, a module, a command that moves images or converts content). It reads the text,
     * renders it and compares it in one transaction that locks the same rows a save locks, so a save made at that
     * moment is never undone nor repeated. A page with no version gets its text as the first one. Writes with no
     * account and the reason `Reviewed`. When a label of the page cannot be read now, nothing is written for it.
     *
     * @return bool whether a version was written
     *
     * @throws LegalHistoryNotWritableException
     */
    public function reviewCurrent(string $page): bool;

    /**
     * The version that says what the page shows now (core#1308): whoever accepts a text accepts this one. The last
     * version, when the page still shows it, read without locking anything. Otherwise the page changed since, or has
     * no version yet, and the one the daily review would keep is kept first, once however many ask at the same time.
     * Null for a page that never had a text. It says nothing of whether the page is published: `published` does.
     *
     * @throws LegalHistoryNotWritableException when a label of the page cannot be read now, or the history cannot be
     *                                          read or written: which version it is stays unknown
     */
    public function versionInForce(string $page): ?LegalPageVersionDTO;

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
