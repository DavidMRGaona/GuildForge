<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * The gaps of the privacy policy that modules fill (core#1278). Each slot is a sentence of the core with a
 * gap: every module with something to say puts one short phrase there, and the core joins them («mesas,
 * torneos y reservas») whatever the combination, one phrase or none included, saying a phrase once however
 * many modules say it. A sentence with no phrase left is left out whole, and a block of the core that
 * several modules share (registrations, repeated registrations, who manages what) appears when one of its
 * slots has a phrase. The phrase is the one that reads right in that sentence, lower case, no full stop.
 * Where a slot has a common phrase, modules that mean the same thing use it, so it is said once.
 */
enum PolicyListSlot: string
{
    /** What people can sign up to, in the shared block of registrations: «eventos», «mesas», «torneos» (read in «su plaza en …» and «se cancelan sus plazas en …») */
    case Places = 'places';

    /** What can be booked, in the same block: «sus reservas» */
    case Bookings = 'bookings';

    /** What people take part in, among the categories of data: «inscripciones», «mesas», «torneos», «reservas» */
    case Participation = 'participation';

    /** Where somebody without an account leaves their data: «se inscriben en una actividad», «responden a una encuesta» */
    case GuestOrigins = 'guest_origins';

    /** What the administration manages and keeps who changed, in the block of who manages what: «el inventario», «los contactos» */
    case ManagedThings = 'managed_things';

    /** What people write, among the categories of data: «mensajes», «respuestas a encuestas» */
    case Written = 'written';

    /** What is kept of somebody with an account while it exists, in the retention list: «inscripciones», «reservas» */
    case OwnRecords = 'own_records';

    /** What the association may note about a person, in the category «Anotaciones de la asociación»: «sus inscripciones», «sus reservas», «su ficha de socio» (always in the plural, as the sentence is) */
    case Notes = 'notes';

    /** The notices that cannot be turned off, among what is obligatory: «inscripciones», «cuotas», «suspensiones del foro», «la fecha elegida en una encuesta» */
    case MandatoryNotices = 'mandatory_notices';

    /** What providers do for the site, among the recipients: «envío del boletín» */
    case Processors = 'processors';

    /** The providers that may treat data outside the EEA on the association's contract, in section 9: «envío del boletín» */
    case OutsideEeaProviders = 'outside_eea_providers';

    /** When the fingerprint of a registration is deleted, in the shared block of repeated registrations: «empieza el torneo», «termina la mesa» */
    case DuplicateGuardEnds = 'duplicate_guard_ends';

    /** What is kept of browsing, among the categories of data: «su elección sobre las cookies» */
    case NavigationData = 'navigation_data';

    /** What is announced on other platforms when it is published: «abre una encuesta general». Read through the gap `{{anunciado}}` of a text, joined with «o», next to what the core announces */
    case Announced = 'announced';

    /**
     * The phrase every module that means it uses, so a phrase said by several modules is said once, in the
     * language of the site (Spanish unless it is English: `en`, `en_GB`…). Null when each module names its
     * own thing.
     */
    public function commonPhrase(string $locale = 'es'): ?string
    {
        $english = str_starts_with(strtolower($locale), 'en');

        return match ($this) {
            self::Participation, self::OwnRecords, self::MandatoryNotices => $english ? 'registrations' : 'inscripciones',
            self::Notes => $english ? 'their registrations' : 'sus inscripciones',
            self::GuestOrigins => $english ? 'sign up for an activity' : 'se inscriben en una actividad',
            self::Bookings => $english ? 'their bookings' : 'sus reservas',
            default => null,
        };
    }

    /**
     * The legal bases the block of the core where the slot is read already explains: a module whose personal
     * data is only that has nothing else to explain, and the test of the bases counts these.
     *
     * @return list<PersonalDataLegalBasis>
     */
    public function coveredBases(): array
    {
        return match ($this) {
            self::Places, self::Bookings => [PersonalDataLegalBasis::Contract],
            self::DuplicateGuardEnds, self::ManagedThings => [PersonalDataLegalBasis::LegitimateInterests],
            default => [],
        };
    }
}
