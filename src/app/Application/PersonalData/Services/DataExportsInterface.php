<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Services;

use App\Application\PersonalData\DTOs\DataExportFailuresDTO;
use App\Application\PersonalData\DTOs\DataExportFileDTO;
use App\Application\PersonalData\DTOs\DataExportStateDTO;
use App\Domain\PersonalData\Exceptions\DataExportRefusedException;

/**
 * «Descargar mis datos» (core#1058): people asking for a copy of their own account's data, prepared
 * in the queue, kept a week on a private disk and handed over to nobody else. What is in the file
 * belongs to PersonalDataArchiveBuilderInterface; the password and the code, to the caller.
 *
 * While impersonating nothing works and nothing shows, in either mode.
 */
interface DataExportsInterface
{
    /**
     * Registers the request, queues the work and mails the person. One a day per account, decided
     * under a lock; a failed one, or one whose file is gone, does not count.
     *
     * The password is checked before calling it, against the account as it was read then:
     * `$passwordMark` says which one it was, and another one now refuses the request, or the copy
     * would be tied to a password whoever asked does not know. `$proveSecondFactor` runs last, still
     * under the lock, once nothing else refuses, so a refused request uses up no code; whatever it
     * throws leaves nothing registered.
     *
     * @param  \Closure(): mixed  $proveSecondFactor
     *
     * @throws DataExportRefusedException
     */
    public function request(string $userId, #[\SensitiveParameter] string $passwordMark, \Closure $proveSecondFactor): void;

    /**
     * When another copy may be asked for; null when it may be now.
     */
    public function nextRequestAt(string $userId): ?\DateTimeImmutable;

    /**
     * Null while impersonating: not even that there is one.
     */
    public function stateFor(string $userId): ?DataExportStateDTO;

    /**
     * The account's own copy, open; null when there is none by that id for that account (somebody
     * else's, expired, not ready, asked for with an earlier password, unknown, malformed), all alike.
     */
    public function open(string $userId, string $exportId): ?DataExportFileDTO;

    /**
     * After a new password: takes away the copies asked for with an earlier one, ready or being
     * prepared, with their files. The requests stay, so they still count for the day; one that had
     * already lost its file is left as it is. Until this runs they cannot be downloaded either.
     */
    public function withdraw(string $userId): void;

    /**
     * Every request of the account and its files; safe to repeat.
     */
    public function forget(string $userId): void;

    /**
     * Deletes what expired with its file and what is left of accounts no longer active, takes away what
     * a new password could not, gives up requests whose job was lost (telling the person) and cleans
     * files no request knows about. Returns how many requests and files went.
     *
     * @return array{exports: int, files: int}
     */
    public function prune(): array;

    /**
     * Null when none failed lately.
     */
    public function recentFailures(): ?DataExportFailuresDTO;
}
