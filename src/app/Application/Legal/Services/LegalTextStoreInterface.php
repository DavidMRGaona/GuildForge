<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;

/**
 * The text and the switch of every legal page as they are stored now (core#1286), read from the table and never
 * from the cache. Whoever saves them and whoever reviews them ask for the same rows to be locked, in the same order,
 * so a review never reads while a save is half way, and two saves never undo each other.
 */
interface LegalTextStoreInterface
{
    /**
     * With `$lock`, the rows of the four pages are locked until the end of the caller's transaction (so it must be
     * inside one).
     *
     * @return array<string, LegalPageSnapshotDTO> by page slug
     */
    public function read(bool $lock = false): array;

    /**
     * What a save reads: like `read(lock: true)`, but the rows a site never saved are created empty first (a null
     * value reads as nothing saved, as a missing row does), so two first saves at once wait for each other. Inside
     * the caller's transaction: when the save does not happen, the rows do not either.
     *
     * @return array<string, LegalPageSnapshotDTO> by page slug
     */
    public function readForSave(): array;
}
