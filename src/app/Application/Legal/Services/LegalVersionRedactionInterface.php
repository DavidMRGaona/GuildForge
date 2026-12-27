<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\LegalDatumSearchDTO;
use App\Application\Legal\DTOs\LegalRedactionResultDTO;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;

/**
 * Covers a personal datum in the old versions of the legal pages (core#1286), in two steps: it looks for it everywhere,
 * and covers only the places a person chose among those. It is not undone.
 *
 * Only whoever holds `privacy.manage` (administration alone) and can manage the pages, checked in both steps, and never
 * while impersonating. What is kept is the day and the account of each time, never what it said. The datum is never
 * written anywhere: database, logs or exceptions.
 */
interface LegalVersionRedactionInterface
{
    /**
     * Every place that says it, in every version of every page. Changes nothing.
     *
     * @throws LegalRedactionRefusedException
     */
    public function search(string $accountId, string $datum): LegalDatumSearchDTO;

    /**
     * Covers the places with those fingerprints, in the two texts of each version. All or nothing: it looks again with the
     * versions locked, and when a place is not exactly what `search()` gave, or its version is the latest of its page,
     * nothing is changed.
     *
     * @param  array<string, list<string>>  $chosen  version id to the fingerprints of its places
     *
     * @throws LegalRedactionRefusedException
     */
    public function cover(string $accountId, string $datum, array $chosen): LegalRedactionResultDTO;
}
