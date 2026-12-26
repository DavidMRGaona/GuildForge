<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for surveys (core#1285): the text the privacy policy had for the module, used while the module offers no pieces of its own.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class SurveysReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'surveys.answers',
                title: 'Encuestas',
                data: 'Sus respuestas y los archivos que suba, para conocer su opinión y mejorar las actividades de la asociación. Si pide el enlace público de una encuesta, también su correo. Si le invitamos a una encuesta sin que tenga cuenta, también el nombre y el correo a los que enviamos la invitación (el correo se borra al cerrar la encuesta) y, hasta que sus datos se anonimicen, una huella de su correo que por sí sola no permite recuperarlo, para poder localizar sus datos si los pide.',
                legalBasis: 'Su consentimiento (art. 6.1.a RGPD), que puede retirar cuando quiera. Las invitaciones por correo a quien no tiene cuenta se envían por el interés legítimo de la asociación en consultar a su comunidad (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::Consent, PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'No. Si no responde, no pasa nada. En las encuestas anónimas el sitio apunta que ha respondido, sin relacionarlo con sus respuestas.',
                retention: 'La indicada en el apartado {{apartado_plazos}}. Los archivos que suba se borran cuando sus datos se anonimizan o cuando se elimina la encuesta. Si la encuesta no tiene fecha de cierre, se considera terminada para cada persona invitada un año después de su última respuesta o del último correo que se le envió. Si pide el borrado con la encuesta abierta, puede quedar una huella de su correo para que no responda dos veces, hasta que la encuesta se cierra o, si no se cierra, hasta que termina y pasa el plazo. Las respuestas de las encuestas anónimas no se pueden relacionar con nadie, así que no se incluyen en la copia de sus datos ni se pueden borrar.',
                order: 10,
            ),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Written, 'respuestas a encuestas'),
            new PolicyListItemDTO(PolicyListSlot::GuestOrigins, 'responden a una encuesta'),
            new PolicyListItemDTO(PolicyListSlot::OwnRecords, 'respuestas a encuestas'),
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'las encuestas'),
            new PolicyListItemDTO(PolicyListSlot::Announced, 'abre una encuesta general'),
            new PolicyListItemDTO(PolicyListSlot::MandatoryNotices, 'la fecha elegida en una encuesta'),
        ];
    }
}
