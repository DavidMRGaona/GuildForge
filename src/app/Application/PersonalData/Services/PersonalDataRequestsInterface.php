<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Services;

use App\Application\PersonalData\DTOs\PersonalDataCopyDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasedDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasurePreviewDTO;
use App\Application\PersonalData\DTOs\PersonalDataFindingsDTO;
use App\Application\PersonalData\DTOs\PersonalDataTargetDTO;
use App\Domain\PersonalData\Exceptions\PersonalDataRequestRefusedException;

/**
 * The administration answering somebody who asks for their data or wants it erased (core#1059), with an
 * account or without one. Everything needs `privacy.manage`, checked here on every call, and is refused
 * while impersonating, looking up included. It fails closed: a source that fails stops all of it. Whoever
 * calls has already asked for the password and the second factor.
 */
interface PersonalDataRequestsInterface
{
    public const string PERMISSION = 'privacy.manage';

    /**
     * The account that proved the address is its own, deactivated ones too, or the address alone.
     *
     * @throws PersonalDataRequestRefusedException
     */
    public function targetOfAddress(string $actorId, #[\SensitiveParameter] string $email): PersonalDataTargetDTO;

    /**
     * @throws PersonalDataRequestRefusedException
     */
    public function targetOfAccount(string $actorId, string $userId): PersonalDataTargetDTO;

    /**
     * Which sources keep something of the person, never what.
     *
     * @throws PersonalDataRequestRefusedException
     */
    public function find(string $actorId, PersonalDataTargetDTO $target): PersonalDataFindingsDTO;

    /**
     * What would be kept. It runs the whole erasure and rolls it back: only when somebody opens the dialog.
     *
     * @throws PersonalDataRequestRefusedException
     */
    public function previewErasure(string $actorId, PersonalDataTargetDTO $target): PersonalDataErasurePreviewDTO;

    /**
     * The same ZIP the person gets from their account settings, whole or not at all, written down in the log.
     *
     * @param  bool  $tellPerson  a mail to the address, so whoever did not ask learns of it
     *
     * @throws PersonalDataRequestRefusedException
     */
    public function export(string $actorId, PersonalDataTargetDTO $target, bool $tellPerson): PersonalDataCopyDTO;

    /**
     * Erases everything of the person, at once and for good. An account in use is deactivated first.
     *
     * @param  string  $acceptance  PersonalDataErasurePreviewDTO::acceptance() of what whoever confirms was shown
     * @param  string|null  $transferArticlesTo  the account that gets the person's articles; null leaves them with the anonymous one
     *
     * @throws PersonalDataRequestRefusedException
     */
    public function erase(string $actorId, PersonalDataTargetDTO $target, string $acceptance, ?string $transferArticlesTo = null): PersonalDataErasedDTO;
}
