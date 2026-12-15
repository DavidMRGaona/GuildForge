<?php

declare(strict_types=1);

/*
 * Usage analytics with Umami (core#942), optional per installation: with the script and the
 * site's website set and valid, the panel's «Analítica» page can switch it on. Changing to
 * another Umami instance is changing these values. See docs/analytics.md.
 */
return [
    // The tracker, an https address ending in `.js` (`https://umami.example.org/script.js`)
    'script_url' => env('UMAMI_SCRIPT_URL'),

    // The Umami website of the public site (UUID)
    'website_id' => env('UMAMI_WEBSITE_ID'),

    // The Umami website of the panel (UUID); without it the panel is not measured in the browser
    'panel_website_id' => env('UMAMI_PANEL_WEBSITE_ID'),

    // Base of Umami's API when it is not the script's folder (https)
    'host_url' => env('UMAMI_HOST_URL'),

    // Pages with a heatmap until the panel saves its own list: paths separated by commas,
    // `/eventos` for one page or `/eventos/*` for every page below it
    'heatmap_paths' => env('UMAMI_HEATMAP_PATHS'),
];
