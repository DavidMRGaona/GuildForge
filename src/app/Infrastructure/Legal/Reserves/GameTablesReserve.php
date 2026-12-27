<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for game tables (core#1285): the text the privacy policy had for the module, used while the module offers no pieces of its own.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class GameTablesReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'game-tables.directors',
                title: 'Mesas de juego y campañas',
                data: 'El nombre, los apellidos, el correo, el teléfono y las notas de quien dirige una mesa o una campaña sin tener cuenta, para mostrar quién dirige y avisarle de lo que pasa en su mesa. Si alguien le invita a una campaña por correo, su correo y el nombre de quien le invita, para enviarle la invitación. La invitación caduca a los 14 días y, si la rechaza, su correo se borra al instante. Para no enviarle invitaciones sin límite, guardamos 30 días una huella de su correo que por sí sola no permite recuperarlo. Si pide unirse a una campaña, guardamos su solicitud y el mensaje que escriba, para que la dirección decida. Si crea o propone una mesa o una campaña con su cuenta, guardamos sus textos, las notas de la revisión y el correo donde quiere recibir los avisos.',
                legalBasis: 'Ejecución del servicio que usted solicita (art. 6.1.b RGPD) para quien dirige. Las invitaciones por correo se envían por el interés legítimo de la asociación en que las personas que lo piden puedan invitar a otras (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::Contract, PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Si no quiere, no dirige ni acepta la invitación.',
                retention: 'Los datos de quien dirige siguen lo indicado para las personas invitadas en el apartado {{apartado_plazos}}. Una campaña sin cerrar se considera terminada un año después de su última actividad. Las solicitudes para unirse a una campaña se conservan mientras exista la cuenta.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'game-tables.history',
                title: 'Historial de inscripciones en mesas',
                data: 'Los cambios de cada inscripción en una mesa y quién los hizo, para poder revisar qué pasó.',
                legalBasis: 'Interés legítimo en el control de los cambios (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Solo existe si alguien se inscribe en una mesa.',
                retention: 'Se borra 12 meses después de la mesa.',
                order: 20,
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Conversaciones de mensajes privados ligadas a una mesa o a una campaña:</strong> Se borran 180 días después de cerrarse.'),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Cualquier persona, que puede ver su nombre público si dirige una mesa o una campaña, salvo que elija no mostrarlo. Si dirige sin tener cuenta, sale el nombre que nos dieron, salvo que se indicara no mostrarlo.'),
        ];
    }

    public function leaving(): array
    {
        return [
            new PolicyLineDTO('Al darse de baja, también sale de las campañas que no han terminado y se retira su solicitud pendiente, y recuperar la cuenta no las devuelve.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Places, 'mesas'),
            new PolicyListItemDTO(PolicyListSlot::Participation, 'mesas'),
            new PolicyListItemDTO(PolicyListSlot::GuestOrigins, 'se inscriben en una actividad'),
            new PolicyListItemDTO(PolicyListSlot::Notes, 'sus inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'inscripciones'),
            new PolicyListItemDTO(PolicyListSlot::DuplicateGuardEnds, 'termina la mesa'),
        ];
    }
}
