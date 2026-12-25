<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * Reserve for the treasury (core#1285, core#1316): the books of the association name who pays and who collects.
 * It says what the treasury's own text says, so a site that has the module without that text reads the same.
 * No number of years is written: the books are kept while they are needed to justify the accounts, a grant or a debt.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class TreasuryReserve extends AbstractPrivacyPolicyPieces
{
    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'treasury.accounting',
                title: 'Contabilidad',
                data: 'El nombre de proveedores y de quien paga o cobra, la identificación fiscal de quien emite una factura, los justificantes, las notas y el texto de los movimientos del banco, para llevar las cuentas de la asociación y justificar las subvenciones. Los números de cuenta y de tarjeta de esos movimientos se guardan tapados.',
                legalBasis: 'Cumplimiento de obligaciones legales (art. 6.1.c RGPD), como llevar la contabilidad (art. 14 de la Ley Orgánica 1/2002) y justificar las subvenciones (Ley 38/2003).',
                legalBases: [PersonalDataLegalBasis::LegalObligation],
                mandatory: 'Solo los datos que hacen falta para justificar un cobro o un pago.',
                retention: 'La indicada en el apartado {{apartado_plazos}}.',
                order: 10,
            ),
            new PolicyUseDTO(
                key: 'treasury.actions',
                title: 'Quién lleva las cuentas',
                data: 'Quién apuntó, cambió, comprobó, cerró o aprobó cada cosa en las cuentas, y cuándo, para saber quién hizo cada una.',
                legalBasis: 'Interés legítimo de la asociación en el control de sus cuentas (art. 6.1.f RGPD).',
                legalBases: [PersonalDataLegalBasis::LegitimateInterests],
                mandatory: 'Sí, para quien lleva las cuentas. Se anota solo al usarlas.',
                retention: 'Mientras se conserven las cuentas. Al anonimizar la cuenta de usuario, deja de llevar su nombre.',
                order: 20,
            ),
        ];
    }

    public function categories(): array
    {
        return [
            new PolicyCategoryDTO('Datos de las cuentas', 'Nombre e identificación fiscal de proveedores y de quien paga o cobra, justificantes y textos de los movimientos del banco.'),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Cuentas y justificantes:</strong> Mientras hagan falta para justificar las cuentas, una subvención o una deuda. No se borran solos. Si usted pide que se borren sus datos, la asociación lo revisa y puede retirar su nombre, también de unas cuentas ya aprobadas, sin cambiar las cifras.', 10),
            new PolicyLineDTO('<strong>Movimientos del banco:</strong> Su texto se borra al aprobarse las cuentas de su ejercicio. El de un movimiento sin resolver, al aprobarse las del siguiente.', 20),
            new PolicyLineDTO('<strong>Historial de cambios de las cuentas:</strong> {{plazo_registros}}. Nunca se borra lo posterior a las últimas cuentas aprobadas.', 30),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Las entidades que conceden una subvención, que reciben la relación de gastos con el nombre y la identificación fiscal de los proveedores, y los justificantes que pidan.'),
        ];
    }

    public function leaving(): array
    {
        return [
            new PolicyLineDTO('Las cuentas de la asociación no cambian, pero lo que usted hizo en ellas deja de llevar su nombre. Si algún texto le nombra, la asociación lo revisa y decide si puede quitarlo.'),
        ];
    }

    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::Processors, 'almacenamiento de justificantes'),
            new PolicyListItemDTO(PolicyListSlot::OutsideEeaProviders, 'almacenamiento de justificantes'),
        ];
    }
}
