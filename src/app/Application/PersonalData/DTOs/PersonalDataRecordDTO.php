<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\PersonalDataContractChecks;
use InvalidArgumentException;

/**
 * One readable piece of a person's export (core#1055): a title («Mesa «La tumba del rey»») and its
 * fields as text, label => value, in the order they are shown («Fecha» => «12 de enero de 2027»).
 * Labels and values are translated and formatted by the source (dates in the display zone); the
 * export page draws them as text, never HTML. `$attachments` are the files the person sent with it
 * (core#1155): they go in the ZIP, linked from this record, while there is room.
 */
final readonly class PersonalDataRecordDTO
{
    /**
     * @param  array<string, string>  $fields
     * @param  list<PersonalDataAttachmentDTO>  $attachments
     */
    public function __construct(
        public string $title,
        public array $fields,
        public array $attachments = [],
    ) {
        if (trim($title) === '') {
            throw new InvalidArgumentException('A personal data record needs a title.');
        }

        // Integer-like labels become int keys in PHP: a label is text, never a number alone
        if (! PersonalDataContractChecks::isTextMap($fields)) {
            throw new InvalidArgumentException('A personal data record holds text fields: label => value.');
        }

        if (! PersonalDataContractChecks::isListOf($attachments, PersonalDataAttachmentDTO::class)) {
            throw new InvalidArgumentException('The files of a personal data record are a list of PersonalDataAttachmentDTO.');
        }
    }
}
