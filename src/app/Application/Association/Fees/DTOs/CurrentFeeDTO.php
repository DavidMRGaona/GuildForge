<?php

declare(strict_types=1);

namespace App\Application\Association\Fees\DTOs;

use App\Domain\Association\Fees\Exceptions\InvalidFeeException;
use App\Domain\Association\Fees\FeePeriod;

/**
 * A fee in force (core#1018): what it is called, how much and how often it is paid and, when it
 * only applies to some members, which. Never anything about a particular member or payment.
 *
 * Texts are kept on one line, without control or format characters, and cut to their maximum.
 */
final readonly class CurrentFeeDTO
{
    public const int LABEL_MAX_LENGTH = 120;

    public const int MEMBER_TYPE_MAX_LENGTH = 60;

    public string $label;

    public ?string $memberType;

    /**
     * @param  int  $amountCents  in the currency's minor unit, 0 for a free fee
     * @param  string  $currency  ISO 4217 code, three capital letters (EUR)
     * @param  ?string  $memberType  who it applies to (Estudiante), null when it applies to every member; empty after cleaning throws
     *
     * @throws InvalidFeeException When the label or a given member type is empty, the amount negative or the currency not a code.
     */
    public function __construct(
        string $label,
        public int $amountCents,
        public string $currency,
        public FeePeriod $period,
        ?string $memberType = null,
    ) {
        $label = $this->oneLine($label, self::LABEL_MAX_LENGTH);
        if ($label === '') {
            throw InvalidFeeException::withoutLabel();
        }

        if ($amountCents < 0) {
            throw InvalidFeeException::negativeAmount();
        }

        if (preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            throw InvalidFeeException::invalidCurrency();
        }

        $this->label = $label;

        if ($memberType !== null) {
            // Never read as "every member": a reduced fee with a broken text must not pass for the general one
            $memberType = $this->oneLine($memberType, self::MEMBER_TYPE_MAX_LENGTH);
            if ($memberType === '') {
                throw InvalidFeeException::emptyMemberType();
            }
        }

        $this->memberType = $memberType;
    }

    /**
     * Text that is not valid UTF-8 comes out empty.
     */
    private function oneLine(string $text, int $maxLength): string
    {
        $oneLine = trim((string) preg_replace(['/\s+/u', '/[\p{Cc}\p{Cf}]/u'], [' ', ''], $text));
        $oneLine = trim((string) preg_replace('/ {2,}/', ' ', $oneLine));

        return mb_strlen($oneLine) > $maxLength
            ? rtrim(mb_substr($oneLine, 0, $maxLength - 1)).'…'
            : $oneLine;
    }
}
