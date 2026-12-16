<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

/**
 * @internal the panel's automatic usage events (core#943), recorded only by the core's panel
 * recorder: `UsagePublisherInterface::record()` refuses every `panel.*` name, so no other code
 * can publish one for a module of its choosing.
 */
interface PanelUsagePublisherInterface
{
    /**
     * @param  string  $resource  the resource or page, as PanelUsageRecorder::resourceName() writes it
     * @param  string  $verb  `created`, `updated`, `deleted`, `restored` or `action`
     * @param  string  $action  the action's name in kebab-case
     * @param  string  $module  the module owning the resource or page, `core` otherwise
     * @param  string  $url  the panel page's route address
     */
    public function recordPanel(string $resource, string $verb, string $action, string $module, string $url): void;
}
