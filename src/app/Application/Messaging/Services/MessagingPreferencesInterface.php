<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Domain\Messaging\Enums\WhoCanWrite;

/**
 * Each person's «Quién puede escribirme» (core#903). Reading never fails open to somebody: a
 * preference that cannot be read is `nobody`.
 */
interface MessagingPreferencesInterface
{
    public function whoCanWrite(string $userId): WhoCanWrite;

    /**
     * @param  list<string>  $userIds
     * @return array<string, WhoCanWrite> every id given, in lower case
     */
    public function whoCanWriteAmong(array $userIds): array;

    /**
     * The person's own choice, to show it to them: a read failure throws instead of answering
     * `nobody`, so their settings never show (and save over) a value they did not choose.
     */
    public function whoCanWriteOrFail(string $userId): WhoCanWrite;

    public function save(string $userId, WhoCanWrite $whoCanWrite): void;
}
