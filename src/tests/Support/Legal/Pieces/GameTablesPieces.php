<?php

declare(strict_types=1);

namespace Tests\Support\Legal\Pieces;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * A hard module written against the contract (core#1278): three uses, guests, campaigns, a conversation
 * that is deleted by a fixed period and a name anybody can see. What the template says about it today.
 */
final class GameTablesPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'game-tables.directors',
                title: 'Mesas de juego y campañas',
                data: 'el nombre, los apellidos, el correo, el teléfono y las notas de quien dirige una mesa o una campaña sin tener cuenta, para mostrar quién dirige y avisarle de lo que pasa en su mesa. Si alguien le invita a una campaña por correo, su correo y el nombre de quien le invita, para enviarle la invitación. La invitación caduca a los 14 días y, si la rechaza, su correo se borra al instante. Para no enviarle invitaciones sin límite, guardamos 30 días una huella de su correo que no permite recuperarlo. Si pide unirse a una campaña, guardamos su solicitud y el mensaje que escriba, para que la dirección decida.',
                legalBasis: 'ejecución del servicio que usted solicita (art. 6.1.b RGPD) para quien dirige. Las invitaciones por correo se envían por el interés legítimo de la asociación en que las personas que lo piden puedan invitar a otras (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract, PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'no. Si no quiere, no dirige ni acepta la invitación.',
                retention: 'los datos de quien dirige siguen lo indicado para las personas invitadas en el apartado 7. Una campaña sin cerrar se considera terminada un año después de su última actividad. Las solicitudes para unirse a una campaña se conservan mientras exista la cuenta. El historial de cambios de cada inscripción en una mesa se borra 12 meses después de la mesa.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'game-tables.registrations',
                title: 'Inscripciones en mesas',
                data: 'los datos que le pedimos en el formulario (por ejemplo nombre, correo y teléfono), para gestionar su plaza en una mesa, y comunicarnos con usted sobre ella. Quien organiza una mesa puede indicar un correo para recibir sus avisos.',
                legalBasis: 'ejecución del servicio que usted solicita (art. 6.1.b RGPD). El historial de cambios de una inscripción en una mesa y el correo de avisos de quien organiza se guardan por interés legítimo (art. 6.1.f).',
                legalBases: [PersonalDataLegalBasis::Contract, PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'sí, los datos que marcamos como necesarios. Sin ellos no podemos tramitar su inscripción.',
                retention: 'la indicada en el apartado 7.',
                order: 20,
            ),
            new PolicyUseDTO(
                key: 'game-tables.duplicates',
                title: 'Prevención de inscripciones repetidas',
                data: 'cuando se inscribe desde la web guardamos una huella de su dirección IP y de su navegador que no permite recuperarlos, para detectar inscripciones repetidas.',
                legalBasis: 'interés legítimo en evitar inscripciones duplicadas (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'sí, la web la crea al inscribirse. Sin ella no podemos comprobar que la inscripción no está repetida.',
                retention: 'se borra cuando termina la mesa.',
                order: 30,
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('Conversaciones de mensajes privados ligadas a una mesa o a una campaña: se borran 180 días después de cerrarse.'),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Si dirige una mesa, cualquiera puede ver su nombre, salvo que elija no mostrarlo.'),
        ];
    }

    public function leaving(): array
    {
        return [
            new PolicyLineDTO('También sale de las campañas que no han terminado y se retira su solicitud pendiente.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Features, 'las mesas de juego', 50),
            new PolicyListItemDTO(PolicyListSlot::Participation, 'mesas'),
            new PolicyListItemDTO(PolicyListSlot::GuestOrigins, 'se inscriben en una mesa'),
            new PolicyListItemDTO(PolicyListSlot::Notes, 'sus inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'inscripciones en mesas'),
            new PolicyListItemDTO(PolicyListSlot::SeatsCancelled, 'mesas'),
        ];
    }
}
