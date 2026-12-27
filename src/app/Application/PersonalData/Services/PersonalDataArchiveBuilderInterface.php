<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Services;

use App\Application\PersonalData\DTOs\PersonalDataArchiveDTO;
use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;
use App\Domain\PersonalData\Exports\DataExportRules;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * Builds the ZIP with everything the site keeps of somebody (core#1058): `index.html`, readable
 * without anything else, and one JSON file per source under `datos/`, and the files the person sent under `archivos/`
 * (core#1155). For an account or an address
 * with no account alike; who may ask for it, where the file is kept and how it is handed over belong
 * to the caller.
 *
 * All or nothing: when any source fails nothing is written and the answer names the sources. The file
 * appears at its place only once whole, readable by its owner alone.
 */
interface PersonalDataArchiveBuilderInterface
{
    /**
     * @param  string  $destination  absolute path of the ZIP, in a folder that exists and no web server serves
     * @param  int  $maxAttachmentBytes  what the person's files may take together; those that do not fit are named in it
     *
     * @throws PersonalDataArchiveException when the file cannot be written; it carries nothing of the person
     */
    public function build(PersonalDataSubject $subject, string $destination, int $maxAttachmentBytes = DataExportRules::MAX_ATTACHMENT_BYTES): PersonalDataArchiveDTO;
}
