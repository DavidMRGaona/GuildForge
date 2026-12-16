<?php

declare(strict_types=1);

namespace App\Application\Analytics\Services;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;

/**
 * Usage analytics with Umami (core#942), optional per installation like real time or browser
 * push: on only with every `UMAMI_*` value valid AND the panel's switch «Medir el uso del sitio»
 * on. Off, or with the settings unreadable, nothing loads, nothing is sent and the security
 * policy stays as it is. Read on every call, never kept: tests and `config:cache` see the
 * current values.
 */
interface AnalyticsConfigurationInterface
{
    /**
     * The installation's Umami, whatever the switch says; null while a value is missing or invalid.
     */
    public function installation(): ?AnalyticsInstallationDTO;

    /**
     * Some `UMAMI_*` value is set but the installation is not valid: reported once per console
     * process, never on a web request.
     */
    public function isIncomplete(): bool;

    /**
     * Installed and switched on.
     */
    public function enabled(): bool;

    /**
     * The installation while on, null otherwise.
     */
    public function site(): ?AnalyticsInstallationDTO;

    /**
     * On, with the panel's website configured and «Medir el panel» on.
     */
    public function measuresPanel(): bool;

    /**
     * Browser errors are reported (core#954): measured, with «Registrar errores del navegador» on.
     * For the site, or for the panel (which also needs the panel to be measured). A setting that
     * cannot be read counts as off.
     */
    public function capturesErrors(bool $panel): bool;

    /**
     * Pages with a heatmap: the panel's list, or the installation's default until it is saved.
     * Empty while off.
     *
     * @return list<AnalyticsPathPattern>
     */
    public function heatmapPaths(): array;

    /**
     * The origin `script-src` gets: the site's while on, the panel's only while the panel is measured.
     */
    public function scriptSource(bool $panel): ?string;

    /**
     * The origin `connect-src` gets, under the same conditions.
     */
    public function connectSource(bool $panel): ?string;
}
