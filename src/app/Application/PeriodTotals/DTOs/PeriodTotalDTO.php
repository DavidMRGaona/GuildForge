<?php

declare(strict_types=1);

namespace App\Application\PeriodTotals\DTOs;

use App\Application\Support\OneLineText;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\PeriodTotals\Exceptions\InvalidPeriodTotalException;
use App\Domain\PeriodTotals\PeriodTotalRule;

/**
 * How much there was of something in a period (core#1333): «Mensajes», 412. Nothing else travels
 * with the figure, on purpose: no id, title, date nor text of anybody. Never add one.
 */
final readonly class PeriodTotalDTO
{
    /** Also of the name of a source */
    public const int LABEL_MAX_LENGTH = 120;

    public string $label;

    /**
     * @param  string  $key  snake_case, 64 characters at most, unique in its source; it never changes
     * @param  string  $label  translated name people read, always the same one: never made from the data. Kept on one line of plain text and cut to its maximum; blank, or not UTF-8, it is refused
     * @param  int  $count  from 0
     *
     * @throws InvalidPeriodTotalException
     */
    public function __construct(
        public string $key,
        string $label,
        public int $count,
    ) {
        $this->label = OneLineText::of($label, self::LABEL_MAX_LENGTH);

        $broken = match (true) {
            ! ActivityIdentifierRule::isAttributeKey($key) => PeriodTotalRule::InvalidKey,
            $this->label === '' => PeriodTotalRule::BlankLabel,
            $count < 0 => PeriodTotalRule::NegativeCount,
            default => null,
        };

        if ($broken instanceof PeriodTotalRule) {
            throw new InvalidPeriodTotalException($broken);
        }
    }
}
