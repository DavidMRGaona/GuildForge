<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageActorDTO;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsageEventDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsPseudonymInterface;
use App\Application\Analytics\Services\PanelUsagePublisherInterface;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Domain\Analytics\Enums\AnalyticsAudience;
use App\Domain\Analytics\Enums\UsageOrigin;
use App\Domain\Analytics\UsageEventRule;
use App\Domain\Analytics\ValueObjects\UsageEventName;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Throwable;

/**
 * Records usage events on the server (core#943): checked against the catalogue when recorded,
 * held until the transaction of the default connection commits (dropped on a rollback), gathered
 * per request or job in UsageEventBuffer and sent by one queued job. Nothing while an
 * impersonation lasts or inside its safety net, for a request that asked not to be tracked or
 * while analytics is off. Never throws: a failure is warned once a day by its class.
 *
 * Like RealtimeMessageRule, nothing is taken on trust: the actor an event comes with is checked
 * again (a pseudonym of the pseudonym's format, a known audience, a clean address), and an event
 * whose actor does not hold is dropped. `panel.*` events only come from the panel's recorder.
 *
 * Everything that lives per request or job (the settings, the impersonation, the buffer) is asked
 * for on each call, so a module keeping the publisher in a singleton never writes to an old one.
 */
final readonly class QueuedUsagePublisher implements PanelUsagePublisherInterface, UsagePublisherInterface
{
    private DailyWarnings $warnings;

    public function __construct(
        private UsageEventCatalogInterface $catalog,
        private DatabaseManager $database,
        private Container $container,
    ) {
        $this->warnings = new DailyWarnings(UsageEventCatalog::WARNING_PREFIX, static fn (): Cache => $container->make(Cache::class));
    }

    public function record(string $name, array $properties = [], ?UsageActorDTO $actor = null): void
    {
        try {
            $parsed = UsageEventName::tryFrom($name);
            if ($parsed instanceof UsageEventName && $parsed->isPanel()) {
                $this->warnings->warn('publisher|panel', 'A panel usage event was recorded outside the panel recorder; it was dropped.', [
                    'name' => $parsed->value,
                    'reason' => 'panel_reserved',
                ]);

                return;
            }

            $this->publish($name, $properties, $actor, null);
        } catch (Throwable $e) {
            $this->warnFailure($e);
        }
    }

    public function recordPanel(string $resource, string $verb, string $action, string $module, string $url): void
    {
        try {
            if (! UsageEventRule::isWord($module)) {
                return;
            }

            $actor = $this->currentActor();
            $this->publish(
                'panel.'.$resource.'.'.$verb,
                ['resource' => $resource, 'action' => $action],
                // The core moves its own actor to the panel's page, so it seals it again
                $actor->measured && $this->container->make(UsageActorSeal::class)->isSealed($actor)
                    ? $this->container->make(UsageActorSeal::class)->seal($actor->inPanel($url))
                    : UsageActorDTO::untracked(),
                $module,
            );
        } catch (Throwable $e) {
            $this->warnFailure($e);
        }
    }

    public function currentActor(): UsageActorDTO
    {
        try {
            if ($this->outOfBounds()) {
                return UsageActorDTO::untracked();
            }

            return $this->container->make(RequestUsageActor::class)->current();
        } catch (Throwable) {
            return UsageActorDTO::untracked();
        }
    }

    /**
     * @param  array<array-key, mixed>  $properties
     */
    private function publish(string $name, array $properties, ?UsageActorDTO $actor, ?string $module): void
    {
        if ($this->outOfBounds() || ! $this->container->make(AnalyticsConfigurationInterface::class)->enabled()) {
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

        $actor ??= $this->container->make(RequestUsageActor::class)->current();
        if (! $actor->measured) {
            return;
        }

        $module ??= $parsed->owner;
        $url = $actor->url ?? UsagePagePath::fixed($module);
        $invalid = $this->invalidActorField($actor, $url);
        if ($invalid !== null) {
            // Which value, never what it held
            $this->warnings->warn('publisher|actor|'.$invalid, 'A usage event came with an actor the core did not make; it was dropped.', [
                'name' => $parsed->value,
                'reason' => 'invalid_actor',
                'field' => $invalid,
            ]);

            return;
        }

        $data = $this->catalog->clean($definition, $properties);
        $this->warnDropped($parsed, $properties, $data);

        $event = new UsageEventDTO(
            name: $parsed->value,
            data: $data + [
                'module' => $module,
                'audience' => $actor->audience,
                'origin' => $actor->origin->value,
            ],
            url: $url,
            pseudonym: $actor->pseudonym,
            panel: $actor->panel,
            timestamp: time(),
            ip: $actor->ip,
            userAgent: $actor->userAgent,
        );

        $this->database->connection()->afterCommit(function () use ($event): void {
            // The buffer of the request or job that commits, whatever this publisher was built in
            $this->container->make(UsageEventBuffer::class)->add($event);
        });
    }

    private function outOfBounds(): bool
    {
        return $this->container->make(ImpersonationContextInterface::class)->isActive()
            || $this->container->make(ImpersonationSafetyNet::class)->isEngaged();
    }

    /**
     * The field of an actor that does not hold, null when every one does.
     */
    private function invalidActorField(UsageActorDTO $actor, string $url): ?string
    {
        if (! $this->container->make(UsageActorSeal::class)->isSealed($actor)) {
            return 'seal';
        }

        // The system's own actor never stands for a web request, which goes through its visitor
        // («do not track» included)
        if ($actor->origin === UsageOrigin::System && $this->inWebRequest()) {
            return 'origin';
        }

        if ($actor->pseudonym !== null && preg_match('/^[0-9a-f]{'.AnalyticsPseudonymInterface::LENGTH.'}$/D', $actor->pseudonym) !== 1) {
            return 'pseudonym';
        }

        if ($actor->audience !== UsageActorDTO::SYSTEM_AUDIENCE && ! AnalyticsAudience::tryFrom($actor->audience) instanceof AnalyticsAudience) {
            return 'audience';
        }

        // The person's address and User-Agent: only a web request's, well formed. Which field, never what it held
        $client = $this->invalidClientField($actor);
        if ($client !== null) {
            return $client;
        }

        // An address of the actor's kind: the panel's for the panel, the site's (or the module's
        // fixed one) otherwise
        if (! UsagePagePath::isClean($url) || $actor->panel !== UsagePagePath::isPanel($url)) {
            return 'url';
        }

        return null;
    }

    private function invalidClientField(UsageActorDTO $actor): ?string
    {
        if ($actor->ip === null && $actor->userAgent === null) {
            return null;
        }

        if ($actor->origin === UsageOrigin::System || $actor->ip === null || $actor->userAgent === null) {
            return 'client';
        }

        if (filter_var($actor->ip, FILTER_VALIDATE_IP) === false) {
            return 'ip';
        }

        if (strlen($actor->userAgent) > UsageActorDTO::MAX_USER_AGENT_LENGTH
            || ! mb_check_encoding($actor->userAgent, 'UTF-8')
            || preg_match(UsageActorDTO::CONTROL_CHARACTERS, $actor->userAgent) === 1
            || preg_match('/\A\s*\z/u', $actor->userAgent) === 1) {
            return 'user_agent';
        }

        return null;
    }

    private function inWebRequest(): bool
    {
        /** @var Request $request */
        $request = $this->container->make('request');

        return $request->route() instanceof Route;
    }

    /**
     * @param  array<array-key, mixed>  $properties
     * @param  array<string, string|bool>  $data
     */
    private function warnDropped(UsageEventName $name, array $properties, array $data): void
    {
        foreach (array_keys($properties) as $key) {
            if (array_key_exists($key, $data)) {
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

    private function warnFailure(Throwable $e): void
    {
        $this->warnings->warn('publisher|failed|'.$e::class, 'A usage event could not be recorded; it was dropped.', [
            'reason' => 'failed',
            'exception' => $e::class,
        ]);
    }
}
