<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\LegalRedactionPreviewDTO;
use App\Application\Legal\DTOs\LegalRedactionResultDTO;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;

/**
 * Covers a personal datum in the old versions of the legal pages (core#1286): the history keeps what was
 * published, but a datum that should not have been in a text (a private address, a name) can be taken out of a
 * version afterwards. It is replaced by a mark in everything the version stores, the text as written and the page as
 * it showed it, and only the day and the account that did it are kept, never what it said. It is not undone.
 *
 * Only whoever holds `privacy.manage` (administration alone) who can also manage the pages; refused while
 * impersonating in any mode. The datum is never written anywhere (database, logs, exceptions).
 */
interface LegalVersionRedactionInterface
{
    /**
     * How many times the datum is in the version and elsewhere, and whether the current text says it: so the
     * person sees it before confirming. Changes nothing.
     *
     * @throws LegalRedactionRefusedException when it is not there, is too short or too long, cannot be covered
     *                                        safely, or the account may not do it
     */
    public function preview(string $accountId, string $versionId, string $datum): LegalRedactionPreviewDTO;

    /**
     * Covers it in the version, or in every version that says it. All or nothing, in one transaction with the rows
     * locked.
     *
     * @throws LegalRedactionRefusedException
     */
    public function cover(string $accountId, string $versionId, string $datum, bool $everywhere): LegalRedactionResultDTO;
}
