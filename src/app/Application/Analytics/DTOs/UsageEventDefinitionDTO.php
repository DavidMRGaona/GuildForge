<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

use App\Domain\Analytics\Enums\UsageEventSource;

/**
 * A usage event a module (or the core) declares it sends (core#943), returned by
 * `ModuleServiceProvider::registerUsageEvents()`. Nothing undeclared leaves: neither an event nor
 * a property.
 */
final readonly class UsageEventDefinitionDTO
{
    /**
     * @param  string  $name  `<module>.<thing>.<verb>`, such as `forum.thread.created`; the module's own
     * @param  string  $label  what it counts, for the people building dashboards (never sent)
     * @param  array<string, UsagePropertyDTO>  $properties  the properties it may carry, by key (snake_case)
     * @param  UsageEventSource  $source  where it may be sent from
     */
    public function __construct(
        public string $name,
        public string $label,
        public array $properties = [],
        public UsageEventSource $source = UsageEventSource::Server,
    ) {}
}
