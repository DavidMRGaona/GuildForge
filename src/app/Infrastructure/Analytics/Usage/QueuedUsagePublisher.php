<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageActorDTO;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsageEventDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\Analytics\UsageEventRule;
use App\Domain\Analytics\ValueObjects\UsageEventName;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Records usage events on the server (core#943): checked against the catalogue when recorded,
 * held until the transaction of the default connection commits (dropped on a rollback), gathered
 * per request or job in UsageEventBuffer and sent by one queued job. Nothing while an
 * impersonation lasts or inside its safety net, for a request that asked not to be tracked or
 * while analytics is off. Never throws: a failure is warned once a day by its class.
 */
final readonly class QueuedUsagePublisher implements UsagePublisherInterface
{
    /** The address of events recorded away from a measured page: one per module */
    public const string FIXED_URL_PREFIX = '/_server/';

    private DailyWarnings $warnings;

    public function __construct(
        private AnalyticsConfigurationInterface $configuration,
        private UsageEventCatalogInterface $catalog,
        private RequestUsageActor $actors,
        private UsageEventBuffer $buffer,
        private ImpersonationContextInterface $impersonation,
        private ImpersonationSafetyNet $safetyNet,
        private DatabaseManager $database,
        Container $container,
    ) {
        $this->warnings = new DailyWarnings(UsageEventCatalog::WARNING_PREFIX, static fn (): Cache => $container->make(Cache::class));
    }

    public function record(string $name, array $properties = [], ?UsageActorDTO $actor = null): void
    {
        try {
            if ($this->impersonation->isActive() || $this->safetyNet->isEngaged() || ! $this->configuration->enabled()) {
                return;
            }

            $definition = $this->catalog->find($name);
            $parsed = UsageEventName::tryFrom($name);
            if (! $definition instanceof UsageEventDefinitionDTO || ! $parsed instanceof UsageEventName || ! $definition->source->allowsServer()) {
                // The name only when it is one: anything else may be whatever a module passed
                $this->warnings->warn('publisher|undeclared|'.($parsed instanceof UsageEventName ? $parsed->value : 'invalid'), 'An undeclared usage event was recorded; it was dropped.', [
                    'name' => $parsed?->value,
                    'reason' => 'undeclared',
                ]);

                return;
            }

            $actor ??= $this->actors->current();
            if (! $actor->measured) {
                return;
            }

            $module = $this->moduleOf($parsed, $properties);
            $data = $this->catalog->clean($definition, $properties);
            $this->warnDropped($parsed, $properties, $data);

            $event = new UsageEventDTO(
                name: $parsed->value,
                data: $data + [
                    'module' => $module,
                    'audience' => $actor->audience,
                    'origin' => $actor->origin->value,
                ],
                url: $actor->url ?? self::FIXED_URL_PREFIX.$module,
                pseudonym: $actor->pseudonym,
                panel: $actor->panel,
                timestamp: time(),
            );

            $this->database->connection()->afterCommit(function () use ($event): void {
                $this->buffer->add($event);
            });
        } catch (Throwable $e) {
            $this->warnings->warn('publisher|failed|'.$e::class, 'A usage event could not be recorded; it was dropped.', [
                'reason' => 'failed',
                'exception' => $e::class,
            ]);
        }
    }

    public function currentActor(): UsageActorDTO
    {
        try {
            if ($this->impersonation->isActive() || $this->safetyNet->isEngaged()) {
                return UsageActorDTO::untracked();
            }

            return $this->actors->current();
        } catch (Throwable) {
            return UsageActorDTO::untracked();
        }
    }

    /**
     * The event's owner, or for the panel's automatic events the module owning the resource,
     * which the core's panel recorder passes as `module`.
     *
     * @param  array<array-key, mixed>  $properties
     */
    private function moduleOf(UsageEventName $name, array $properties): string
    {
        if (! $name->isPanel()) {
            return $name->owner;
        }

        $module = $properties['module'] ?? null;

        return is_string($module) && UsageEventRule::isWord($module) ? $module : UsageEventRule::CORE_OWNER;
    }

    /**
     * @param  array<array-key, mixed>  $properties
     * @param  array<string, string|bool>  $data
     */
    private function warnDropped(UsageEventName $name, array $properties, array $data): void
    {
        foreach (array_keys($properties) as $key) {
            if (array_key_exists($key, $data) || ($name->isPanel() && $key === 'module')) {
                continue;
            }

            // The key only when it is one; never the value
            $shown = is_string($key) && UsageEventRule::isPropertyKey($key) ? $key : null;
            $this->warnings->warn('publisher|dropped|'.$name->value.'|'.($shown ?? 'invalid'), 'A usage event property was undeclared or did not fit its type; it was dropped.', [
                'name' => $name->value,
                'property' => $shown,
                'reason' => 'dropped_property',
            ]);
        }
    }
}
