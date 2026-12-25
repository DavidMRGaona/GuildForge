<?php

declare(strict_types=1);

namespace App\Infrastructure\Cookies;

use App\Modules\ModuleLoader;

/**
 * The running module that asks visitors which cookies they accept (`providesCookieConsent()`), if there is
 * one. Without it `hasCookieConsent()` always answers no, so the cookies that need consent are never set.
 *
 * @internal
 */
final readonly class ConsentModule
{
    public function __construct(
        private ModuleLoader $loader,
    ) {}

    /**
     * Its name, or null. A module that cannot answer throws: whoever asks says it does not know.
     */
    public function name(): ?string
    {
        foreach ($this->loader->getLoadedProviders() as $provider) {
            if ($provider->providesCookieConsent()) {
                return $provider->moduleName();
            }
        }

        return null;
    }
}
