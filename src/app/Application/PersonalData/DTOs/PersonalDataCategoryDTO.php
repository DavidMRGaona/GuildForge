<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Domain\PersonalData\PersonalDataLegalBasis;
use InvalidArgumentException;

/**
 * One kind of personal data a source keeps (core#1055): what it is («Nombre, email y teléfono de
 * quien se apunta»), what it is kept for («Organizar las partidas») and on what legal basis. Shown in
 * the person's export and in the panel; both texts translated.
 */
final readonly class PersonalDataCategoryDTO
{
    public const int MAX_LABEL_LENGTH = 120;

    public const int MAX_PURPOSE_LENGTH = 300;

    public function __construct(
        public string $label,
        public string $purpose,
        public PersonalDataLegalBasis $legalBasis,
    ) {
        if (trim($label) === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            throw new InvalidArgumentException('A personal data category needs a label of at most '.self::MAX_LABEL_LENGTH.' characters.');
        }

        if (trim($purpose) === '' || mb_strlen($purpose) > self::MAX_PURPOSE_LENGTH) {
            throw new InvalidArgumentException('A personal data category needs a purpose of at most '.self::MAX_PURPOSE_LENGTH.' characters.');
        }
    }
}
