<?php

declare(strict_types=1);

namespace App\Infrastructure\Association\Fees;

use App\Application\Association\Fees\Contracts\FeeScheduleProviderInterface;
use App\Application\Association\Fees\DTOs\CurrentFeeDTO;
use App\Application\Association\Fees\DTOs\FeeScheduleResultDTO;
use App\Application\Association\Fees\Services\FeeScheduleInterface;
use App\Domain\Association\Fees\Exceptions\InvalidFeeException;
use App\Infrastructure\Modules\SingleProviders\ResolvedSingleProvider;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use Throwable;
use TypeError;

/**
 * Reads the fees in force from the one module that offers them (core#1018). The provider is
 * built on every call; anything that goes wrong gives Unavailable, never a partial or empty list.
 */
final readonly class FeeScheduleReader implements FeeScheduleInterface
{
    public const string WARNING_PREFIX = 'fee_schedule:warned:';

    public const string WARNING_MESSAGE = 'The fee schedule could not be read';

    /**
     * @param  SingleProvider<FeeScheduleProviderInterface>  $provider
     */
    public function __construct(private SingleProvider $provider) {}

    public function currentFees(): FeeScheduleResultDTO
    {
        $resolved = $this->provider->resolve();
        if (! $resolved instanceof ResolvedSingleProvider) {
            return FeeScheduleResultDTO::unavailable();
        }

        try {
            $fees = $resolved->instance->currentFees();
        } catch (Throwable $exception) {
            $this->provider->warn($resolved, $this->buildsAnInvalidFee($exception) ? 'broke_contract' : 'threw', $exception);

            return FeeScheduleResultDTO::unavailable();
        }

        if (! $this->isListOfFees($fees)) {
            $this->provider->warn($resolved, 'broke_contract');

            return FeeScheduleResultDTO::unavailable();
        }

        return FeeScheduleResultDTO::read($fees);
    }

    /**
     * A fee the provider could not build: one breaking a rule, or given a value of the wrong type
     * (a TypeError raised by the constructor itself, which is the top frame of its trace).
     */
    private function buildsAnInvalidFee(Throwable $exception): bool
    {
        if ($exception instanceof InvalidFeeException) {
            return true;
        }

        $frame = $exception->getTrace()[0] ?? [];

        return $exception instanceof TypeError
            && ($frame['class'] ?? null) === CurrentFeeDTO::class
            && $frame['function'] === '__construct';
    }

    /**
     * Checked on a value read as mixed: a module may answer anything, whatever its PHPDoc says.
     */
    private function isListOfFees(mixed $fees): bool
    {
        return is_array($fees)
            && array_is_list($fees)
            && array_all($fees, static fn (mixed $fee): bool => $fee instanceof CurrentFeeDTO);
    }
}
