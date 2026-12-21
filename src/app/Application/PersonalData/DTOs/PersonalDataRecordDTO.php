<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Application\PersonalData\PersonalDataContractChecks;
use InvalidArgumentException;

/**
 * One readable piece of a person's export (core#1055): a title («Mesa «La tumba del rey»») and its
 * fields as text, label => value, in the order they are shown («Fecha» => «12 de enero de 2027»).
 * Labels and values are translated and formatted by the source (dates in the display zone); the
 * export page draws them as text, never HTML.
 */
final readonly class PersonalDataRecordDTO
{
    /**
     * @param  array<string, string>  $fields
     */
    public function __construct(
        public string $title,
        public array $fields,
    ) {
        if (trim($title) === '') {
            throw new InvalidArgumentException('A personal data record needs a title.');
        }

        // Integer-like labels become int keys in PHP: a label is text, never a number alone
        if (! PersonalDataContractChecks::isTextMap($fields)) {
            throw new InvalidArgumentException('A personal data record holds text fields: label => value.');
        }
    }
}
