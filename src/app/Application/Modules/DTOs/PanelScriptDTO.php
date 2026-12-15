<?php

declare(strict_types=1);

namespace App\Application\Modules\DTOs;

/**
 * A script of a module the admin panel loads (core#946): a TypeScript entry under the module's
 * `resources/js/panel/`, built by defineModuleConfig, loaded only on the panel pages listed. A page
 * is named by its class, or a resource's pages by the resource class. The script bundles what it
 * needs: the panel has no import map, so it can import neither a shared package nor the core's
 * public frontend API (the module build stops on it).
 */
final readonly class PanelScriptDTO
{
    /**
     * @param  string  $entry  path from the module root, e.g. `resources/js/panel/barcode-scanner.ts`
     * @param  list<string>  $pages  Filament page or resource classes
     */
    public function __construct(
        public string $entry,
        public array $pages,
    ) {}
}
