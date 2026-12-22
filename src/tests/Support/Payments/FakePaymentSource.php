<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\DTOs\PaymentHistoryPageDTO;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A payment source without payments; tests extend it to change what they need.
 */
class FakePaymentSource implements PaymentSourceInterface
{
    public function type(): string
    {
        return 'example-module.payment';
    }

    public function label(): string
    {
        return 'Cobros de ejemplo';
    }

    public function payment(string $paymentId): ?PaymentDTO
    {
        return null;
    }

    public function history(string $since, ?string $cursor, int $limit): PaymentHistoryPageDTO
    {
        return new PaymentHistoryPageDTO([], null);
    }

    public function describe(array $paymentIds, ?Authenticatable $viewer): array
    {
        return [];
    }
}
