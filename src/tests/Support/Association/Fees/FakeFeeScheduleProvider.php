<?php

declare(strict_types=1);

namespace Tests\Support\Association\Fees;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Fees\DTOs\CurrentFeeDTO;
use Throwable;

/**
 * A fee schedule provider for tests (core#1018): answers the fees it was given, or throws the
 * failure it was given, and counts how many times it was asked. Module tests use it, through
 * FakesFeeSchedule, to stand for the module that offers the fees.
 */
class FakeFeeScheduleProvider implements FeeScheduleProviderInterface
{
    public int $calls = 0;

    /**
     * @param  list<CurrentFeeDTO>  $fees
     */
    public function __construct(
        public array $fees = [],
        public ?Throwable $failure = null,
    ) {}

    public function currentFees(): array
    {
        $this->calls++;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->fees;
    }
}
