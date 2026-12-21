<?php

declare(strict_types=1);

namespace App\Domain\Association\Fees;

/**
 * How often a fee is paid (core#1018). A closed list owned by the core, so whoever shows a fee
 * knows every case: a module offering fees maps its own periods onto these.
 */
enum FeePeriod: string
{
    /** Once a year, from January to December */
    case CalendarYear = 'calendar_year';

    /** Once per academic year (September to June, or as the association counts it) */
    case AcademicYear = 'academic_year';

    /** Once a year, counted from the day the person joined */
    case TwelveMonths = 'twelve_months';

    case Monthly = 'monthly';

    /** Paid once, never renewed */
    case OneOff = 'one_off';

    public function label(): string
    {
        return __('association.fee_periods.'.$this->value);
    }
}
