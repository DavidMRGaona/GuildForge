<?php

declare(strict_types=1);

namespace App\Infrastructure\Association\Grants;

use App\Application\Association\Grants\Contracts\ReceivedGrantsProviderInterface;
use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use App\Application\Association\Grants\DTOs\ReceivedGrantsResultDTO;
use App\Application\Association\Grants\Services\ReceivedGrantsInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\Association\Grants\Exceptions\InvalidReceivedGrantException;
use App\Infrastructure\Modules\SingleProviders\ResolvedSingleProvider;
use App\Infrastructure\Modules\SingleProviders\SingleProvider;
use App\Infrastructure\Support\DailyWarnings;
use Throwable;
use TypeError;

/**
 * Reads the grants from the one module that keeps them (core#1026). The provider is built on every
 * call; anything that goes wrong gives Unavailable, never a partial or empty list.
 *
 * With nobody offering them, the modules are asked too (core#1055): one that should be running and
 * is not may be the one that keeps them. Which module does is not known here, so any broken one is
 * enough.
 */
final readonly class ReceivedGrantsReader implements ReceivedGrantsInterface
{
    public const string WARNING_PREFIX = 'received_grants:warned:';

    public const string WARNING_MESSAGE = 'The received grants could not be read';

    /**
     * @param  SingleProvider<ReceivedGrantsProviderInterface>  $provider
     */
    public function __construct(
        private SingleProvider $provider,
        private InactiveModulesInterface $modules,
        private DailyWarnings $warnings,
    ) {}

    public function current(): ReceivedGrantsResultDTO
    {
        if (! $this->provider->isOffered()) {
            return $this->mayBeMissingAModule() ? ReceivedGrantsResultDTO::unavailable() : ReceivedGrantsResultDTO::notOffered();
        }

        $resolved = $this->provider->resolve();
        if (! $resolved instanceof ResolvedSingleProvider) {
            return ReceivedGrantsResultDTO::unavailable();
        }

        try {
            $grants = $resolved->instance->receivedGrants();
        } catch (Throwable $exception) {
            $broken = $exception instanceof InvalidReceivedGrantException ? $exception : null;
            $this->provider->warn($resolved, $this->buildsAnInvalidGrant($exception) ? 'broke_contract' : 'threw', $exception, [
                'rule' => $broken?->rule->value,
                'grant' => $broken?->grantId,
            ]);

            return ReceivedGrantsResultDTO::unavailable();
        }

        $problem = $this->problemOf($grants);
        if ($problem !== null) {
            [$reason, $grantId] = $problem;
            $this->provider->warn($resolved, $reason, details: ['grant' => $grantId]);

            return ReceivedGrantsResultDTO::unavailable();
        }

        return ReceivedGrantsResultDTO::read($resolved->module, $grants);
    }

    /**
     * Whether a module that should be running is not, or that cannot be known (warned)
     */
    private function mayBeMissingAModule(): bool
    {
        try {
            $broken = $this->modules->read()->broken;
        } catch (Throwable $exception) {
            $this->warnings->warn('modules_unreadable', self::WARNING_MESSAGE, [
                'contract' => ReceivedGrantsProviderInterface::class,
                'reason' => 'modules_unreadable',
                'exception' => $exception::class,
            ]);

            return true;
        }

        foreach ($broken as $module) {
            $this->warnings->warn($module.'|module_not_loaded', self::WARNING_MESSAGE, [
                'contract' => ReceivedGrantsProviderInterface::class,
                'module' => $module,
                'reason' => 'module_not_loaded',
            ]);
        }

        return $broken !== [];
    }

    /**
     * A grant the provider could not build: one breaking a rule, or given a value of the wrong type
     * (a TypeError raised by the constructor itself, which is the top frame of its trace).
     */
    private function buildsAnInvalidGrant(Throwable $exception): bool
    {
        if ($exception instanceof InvalidReceivedGrantException) {
            return true;
        }

        $frame = $exception->getTrace()[0] ?? [];

        return $exception instanceof TypeError
            && ($frame['class'] ?? null) === ReceivedGrantDTO::class
            && $frame['function'] === '__construct';
    }

    /**
     * Why the answer is refused and the grant at fault, or null when it is right. Read as mixed: a
     * module may answer anything, whatever its PHPDoc says.
     *
     * @return array{string, string|null}|null
     */
    private function problemOf(mixed $grants): ?array
    {
        if (! is_array($grants) || ! array_is_list($grants) || ! array_all($grants, static fn (mixed $grant): bool => $grant instanceof ReceivedGrantDTO)) {
            return ['broke_contract', null];
        }

        $seen = [];
        foreach ($grants as $grant) {
            if (isset($seen[$grant->id])) {
                return ['repeated_id', $grant->id];
            }

            $seen[$grant->id] = true;
        }

        return null;
    }
}
