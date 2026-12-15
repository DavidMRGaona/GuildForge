# Panel scripts

A module can run a script of its own on some pages of the admin panel: a barcode scanner that fills an inventory form, a live preview, a widget the panel does not offer. The core builds the script with the rest of the module and loads it only on the pages that ask for it. For the rest of the module SDK, see the [module development guide](./README.md).

Requirement: set `requires.core` in `module.json` to the core release that introduces it (the one with core#946). On an older core the build leaves the script out and nothing loads it.

## Writing the script

Put each script as a TypeScript file under `resources/js/panel/` (subfolders allowed):

```
resources/js/panel/barcode-scanner.ts
resources/js/panel/forms/autofill.ts
```

`defineModuleConfig` builds every `.ts` file there as an entry of its own, next to the module's Vue components and pages, into the module's build (`public/build/modules/<module>/`, listed in its `manifest.json` under its path). Nothing else in `vite.config.ts` changes.

The panel is Livewire and Alpine, not the site's Vue app, and it has no import map. So a panel script **bundles everything it needs**:

- It may import the module's own files (shared with its pages if you like) and the packages the module declares in its `package.json` `dependencies`.
- It may not import a package the core shares with modules (`vue`, `@inertiajs/vue3`…) or the core's public frontend API (`@/…`), directly or through another file: those stay out of the build for the site's import map, and in the panel the import would fail. The build stops with the file and the import it reaches.

Keep it to what the page needs. Talk to the page through the DOM, Alpine and Livewire events (`Livewire.dispatch()`, `$wire`), never through the core's sources.

## Loading it on a page

List the script in the module's service provider, with the pages that load it:

```php
use App\Application\Modules\DTOs\PanelScriptDTO;
use Modules\Inventory\Filament\Resources\ItemResource\Pages\CreateItem;
use Modules\Inventory\Filament\Resources\ItemResource\Pages\EditItem;

public function registerPanelScripts(): array
{
    return [
        new PanelScriptDTO('resources/js/panel/barcode-scanner.ts', [CreateItem::class, EditItem::class]),
    ];
}
```

- `entry`: the path from the module root, exactly as under `resources/js/panel/`, ending in `.ts`.
- `pages`: Filament page classes, or a resource class for every page of that resource (Filament gives a resource page both as its render-hook scopes).

The core adds the tags at the end of those pages (`PanelsRenderHook::SCRIPTS_AFTER`): `<script type="module">` from the module's build, and a `<link rel="stylesheet">` for the CSS the script imports. A script listed twice, or by two of the page's scopes, is loaded once. In development, while the core's Vite server runs (`public/hot`), it is loaded from the module's sources through that server instead.

## When it cannot load

It never breaks the page. The script is left out, and a warning is logged once a day (`Module panel script left out`, with `module`, `entry` and `reason`), when:

| `reason` | What happened |
|----------|---------------|
| `invalid_entry` | The entry is not a `.ts` file under `resources/js/panel/` (or climbs out of it) |
| `no_pages` | The declaration names no page |
| `no_manifest` | The module has no build (`npm run build:module -- <module>` or `php artisan module:build`) |
| `unreadable_manifest` | The module's `manifest.json` is not valid JSON |
| `not_built` | The build has no entry for the script (built before the file existed) |
| `invalid_file` | The manifest names a file outside the module's build folder |

## Security

- The panel's Content Security Policy (core#932) allows scripts from the site itself, which is where the module's build is served from: nothing to add.
- A script runs with the signed-in person's panel session. Treat what it reads from the page or a device (a scanned code) as input: send it to the server through the page's own Livewire actions, which check permissions again, never to another site.
- If the script needs the camera, the page also declares it: see [Camera](./camera.md).
