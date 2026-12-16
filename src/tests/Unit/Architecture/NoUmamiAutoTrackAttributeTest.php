<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Clicks that matter are sent from code with `trackUsage()` (core#944), never with Umami's
 * `data-umami-event` attributes: the tracker runs with `data-auto-track="false"`, which does not
 * attend them, and an attribute in a template would name an event outside the catalog.
 */
final class NoUmamiAutoTrackAttributeTest extends TestCase
{
    public function test_no_template_of_the_core_uses_data_umami_event_attributes(): void
    {
        $offenders = [];
        foreach (['resources/js', 'resources/views'] as $folder) {
            $base = dirname(__DIR__, 3).'/'.$folder;
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = (string) $file;
                if (preg_match('/\.(vue|blade\.php|html)$/', $path) !== 1 || str_contains($path, '/__tests__/')) {
                    continue;
                }

                if (preg_match('/data-umami-event/i', (string) file_get_contents($path)) === 1) {
                    $offenders[] = substr($path, strlen(dirname(__DIR__, 3)) + 1);
                }
            }
        }

        $this->assertSame([], $offenders, 'Send clicks with trackUsage() from code; data-umami-event is not attended.');
    }
}
