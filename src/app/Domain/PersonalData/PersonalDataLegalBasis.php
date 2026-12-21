<?php

declare(strict_types=1);

namespace App\Domain\PersonalData;

/**
 * Why a source may keep a category of personal data (core#1055): the six bases of art. 6.1 of the
 * GDPR, in its order. Shown to the person in their export and in the panel.
 */
enum PersonalDataLegalBasis: string
{
    /** a) The person agreed (a newsletter, a guest who asked to be told) */
    case Consent = 'consent';

    /** b) Needed for what the person asked for (a place at a table, a booking, a membership) */
    case Contract = 'contract';

    /** c) A law requires it (the members' register, accounts) */
    case LegalObligation = 'legal_obligation';

    /** d) Somebody's vital interests */
    case VitalInterests = 'vital_interests';

    /** e) A task in the public interest */
    case PublicInterest = 'public_interest';

    /** f) The association's legitimate interests (security records, preventing abuse) */
    case LegitimateInterests = 'legitimate_interests';

    public function label(): string
    {
        return __('personal_data.legal_bases.'.$this->value);
    }
}
