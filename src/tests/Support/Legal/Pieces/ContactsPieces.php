<?php

declare(strict_types=1);

namespace Tests\Support\Legal\Pieces;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * An easy module written against the contract (core#1278): one use, one category, one line of retention
 * with a label, and two phrases.
 */
final class ContactsPieces extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'contacts.people',
                title: 'Contactos de otras organizaciones',
                data: 'el nombre, el cargo, el correo, el teléfono y las notas de quien atiende a la asociación en otras organizaciones, como tiendas, proveedores o instituciones, y lo hablado con su organización. Son personas que normalmente no tienen cuenta. Sirve para saber a quién dirigirse y recordar lo que se ha hablado.',
                legalBasis: 'interés legítimo de la asociación en relacionarse con otras organizaciones (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'no. La asociación anota los datos profesionales de contacto que la propia persona o su organización facilitan.',
                retention: 'la indicada en el apartado 7.',
                order: 60,
            ),
        ];
    }

    public function categories(): array
    {
        return [
            new PolicyCategoryDTO('Datos de contacto de otras organizaciones', 'cargo, correo electrónico, teléfono y notas de las personas de contacto de otras organizaciones.'),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('Contactos de otras organizaciones: mientras la organización esté activa. Si se archiva, durante {{plazo_contactos}} desde que se archiva, desde la última anotación de su historial o desde la última persona añadida, lo que sea más reciente. Después se borran esas personas. La organización y sus acuerdos se conservan.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Features, 'los contactos de otras organizaciones', 90),
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'los contactos'),
        ];
    }
}
