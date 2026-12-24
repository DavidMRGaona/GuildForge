<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * The enumerations of the privacy policy that modules add to (core#1278). Each slot is a sentence of the
 * core with a gap: every module with something to say puts one short phrase there, and the core joins
 * them («mesas, torneos y reservas») whatever the combination, one phrase or none included. A sentence
 * with no phrase left is left out whole. The phrase is the one that reads right in that sentence.
 */
enum PolicyListSlot: string
{
    /** What the site offers, in the introduction of the uses: «las mesas de juego», «el boletín» */
    case Features = 'features';

    /** What people take part in, among the categories of data: «mesas», «torneos» */
    case Participation = 'participation';

    /** Where somebody without an account leaves their data: «se inscriben en una actividad», «responden a una encuesta» */
    case GuestOrigins = 'guest_origins';

    /** What the administration manages and keeps who changed: «el inventario», «los contactos» */
    case ManagedThings = 'managed_things';

    /** What people write, among the categories of data: «respuestas a encuestas» */
    case Written = 'written';

    /** What is kept of somebody with an account while it exists, in the retention list: «inscripciones», «reservas» */
    case OwnRecords = 'own_records';

    /** What the association may note about a person: «su ficha de socio», «sus reservas» */
    case Notes = 'notes';

    /** What a person must give for the service, as examples: «inscripciones», «cuotas» */
    case Mandatory = 'mandatory';

    /** Where somebody's places are cancelled when they leave: «eventos», «mesas», «torneos» */
    case SeatsCancelled = 'seats_cancelled';

    /** What providers do for the site: «envío del boletín» */
    case Processors = 'processors';

    /** What is announced on other platforms when it is published: «abre una encuesta general» */
    case Announced = 'announced';
}
