<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;

/**
 * The usage events the core and the modules declare (core#943). A definition that is invalid,
 * names another owner or is declared twice (both copies) is left out, with a warning once a day
 * that names the reason, never a label. A singleton filled at boot.
 */
interface UsageEventCatalogInterface
{
    /**
     * @param  array<array-key, mixed>  $definitions  anything but a definition is left out with a warning
     * @param  string|null  $module  the module declaring them; null for the core
     */
    public function registerMany(array $definitions, ?string $module = null): void;

    /**
     * The definition of a declared event, the panel's automatic ones included; null otherwise.
     */
    public function find(string $name): ?UsageEventDefinitionDTO;

    /**
     * The properties of a declared event as they may leave: undeclared keys and values that do
     * not fit their type are dropped, counts turned into buckets, texts cleaned and cut.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<string, string|bool>
     */
    public function clean(UsageEventDefinitionDTO $definition, array $properties): array;

    /**
     * The events the browser may send, with their properties, for the `analytics` prop.
     *
     * @return array<string, array<string, array{type: string, choices?: list<string>, maxLength?: int}>>
     */
    public function forBrowser(): array;

    /**
     * Every declared event (the panel's automatic ones aside), for tests and documentation.
     *
     * @return array<string, UsageEventDefinitionDTO>
     */
    public function all(): array;
}
