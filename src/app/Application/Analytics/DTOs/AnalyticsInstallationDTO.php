<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

/**
 * Where this installation's Umami lives (core#942), read from the environment only: never from
 * the panel, since the site's security policy opens to these origins and every page loads the
 * script from there. Changing instance is changing these values.
 */
final readonly class AnalyticsInstallationDTO
{
    public function __construct(
        /** The tracker, `https://…/script.js` */
        public string $scriptUrl,
        /** The Umami website of the public site */
        public string $websiteId,
        /** The Umami website of the panel; null: the panel is not measured in the browser */
        public ?string $panelWebsiteId,
        /** Base of Umami's API (`/api/send`), without a trailing slash: the script's folder unless set apart */
        public string $hostUrl,
    ) {}

    /**
     * Umami's session recorder (heatmaps), served next to the tracker.
     */
    public function recorderUrl(): string
    {
        return substr($this->scriptUrl, 0, (int) strrpos($this->scriptUrl, '/')).'/recorder.js';
    }

    /**
     * The origin scripts are loaded from (tracker and recorder), for `script-src`.
     */
    public function scriptOrigin(): string
    {
        return $this->originOf($this->scriptUrl);
    }

    /**
     * The origin the browser sends to, for `connect-src`.
     */
    public function hostOrigin(): string
    {
        return $this->originOf($this->hostUrl);
    }

    private function originOf(string $url): string
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) && isset($parts['scheme']) ? strtolower($parts['scheme']) : 'https';
        $host = is_array($parts) && isset($parts['host']) ? strtolower($parts['host']) : '';
        $port = is_array($parts) && isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.'://'.$host.$port;
    }
}
