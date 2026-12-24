<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Reserves;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Domain\Legal\Enums\PolicyListSlot;

/**
 * Reserve for the inventory (core#1285): the module only adds itself to what the administration manages and keeps who changed.
 *
 * Delete this class and its line in PolicyReserves when the module publishes its pieces.
 */
final class InventoryReserve extends AbstractPrivacyPolicyPieces
{
    public function listItems(): array
    {
        return [
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'el inventario'),
        ];
    }
}
