# Camera

The core closes the camera on every page: the site (`SecurityHeadersMiddleware`) and the panel (`PanelPermissionsPolicy`, first in the panel's middleware) send `Permissions-Policy: camera=(), microphone=(), geolocation=(self)`, so the browser refuses `getUserMedia()` without asking. Both take the value from one place, `AllowCameraOnThisPage::permissionsPolicy()`. Before core#929 the panel sent no `Permissions-Policy` at all, so any panel page could ask for the camera; it now follows the same rule as the site. A page that really needs the camera (reading a barcode with the phone, for instance a scanner that fills an inventory form) declares it, and only its answers carry `camera=(self)`. For the rest of the module SDK, see the [module development guide](./README.md).

Requirement: set `requires.core` in `module.json` to the core release that introduces it (the one with core#929). On an older core the page class still loads (`AllowCameraOnThisPage::class` is only a name), but every request to a page declaring it answers 500, because Laravel cannot resolve the middleware class or the `camera` alias.

## What changes

| Page | `Permissions-Policy` |
|------|----------------------|
| Any page | `camera=(), microphone=(), geolocation=(self)` |
| A page that declares the camera | `camera=(self), microphone=(), geolocation=(self)` |

- `camera=(self)`: the site itself, never a frame of another service and never `camera=*`.
- The microphone stays closed and geolocation stays as it is, whatever a page declares.
- The browser still asks the person before opening the camera; the header only lets it ask.
- In the panel this is the only security header the core adds; the panel's other headers are not part of this contract.

## Declaring it

The declaration is the route middleware `App\Http\Middleware\AllowCameraOnThisPage` (alias `camera`). It only marks the request; the core's security headers read the mark. A header, query parameter or field sent by the browser never sets it.

A panel page or a resource page lists it in Filament's route middleware:

```php
use App\Http\Middleware\AllowCameraOnThisPage;

final class CreateItem extends CreateRecord
{
    protected static string|array $routeMiddleware = [AllowCameraOnThisPage::class];
}
```

A site route adds the alias:

```php
Route::get('/inventario/escanear', ScanController::class)->middleware('camera');
```

A disabled module registers neither its routes nor its panel pages, so whatever it declares counts for nothing.

## Rules

- **Only the pages that open the camera.** Declare it on the exact page with the scanner (the create or edit page of a record), never on a list, a whole resource, a whole panel or a route group. Every page that does not need it keeps the camera closed.
- **The first load rules.** The browser applies the header of the document it loaded, not of the requests made afterwards. A Livewire request on the page (saving, opening a modal) does not change it, and the panel is not a single-page application: each panel page is a full load that carries its own header, and a core test fails if that ever changes. A site page reached through an Inertia visit keeps the header of the first page loaded in that tab, so a site page that opens the camera is reached with a full load (a plain `<a>` link or `window.location`), not an Inertia visit.
- **Open it from a click.** Ask for the camera only when the person presses a button («Escanear»), never on page load, and stop the stream (`track.stop()`) as soon as the code is read or the dialog closes.
- **Keep a way without the camera.** A refused permission, a desktop without a camera or a browser that blocks it must leave the field usable by typing the code.
- **Nothing leaves the browser.** Read the image in the page; send the decoded code, never frames or photos, unless the feature is about storing a photo and says so.
