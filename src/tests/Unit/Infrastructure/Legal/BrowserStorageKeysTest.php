<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Legal;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * The cookie policy lists what the core keeps in the browser (BrowserList::ofTheCore(), core#1307). A file
 * that starts using cookies, `localStorage` or `sessionStorage` fails here until its key is listed there.
 */
final class BrowserStorageKeysTest extends TestCase
{
    /** File => the key it uses, as BrowserList names it */
    private const array KNOWN = [
        'resources/js/composables/useMailPreferencesView.ts' => 'mail-preferences-view',
        'resources/js/stores/useAppStore.ts' => 'themeMode',
        'resources/js/utils/analytics/errors.ts' => 'usage-analytics-errors',
        'resources/js/utils/analytics/search.ts' => 'usage-searches-seen',
        // Reads XSRF-TOKEN, one of CoreCookies
        'resources/js/utils/csrf.ts' => 'XSRF-TOKEN',
        'resources/js/utils/webPush.ts' => 'webPush.synced:',
        'resources/views/app.blade.php' => 'themeMode',
        'resources/views/filament/components/expand-active-navigation-group.blade.php' => 'filament:',
    ];

    #[Test]
    public function every_file_that_uses_the_browser_storage_is_known_with_its_key(): void
    {
        $files = Finder::create()->files()->in([base_path('resources/js'), base_path('resources/views')])
            ->name(['*.ts', '*.vue', '*.js', '*.php'])->notPath('__tests__')
            ->contains('/\b(?:localStorage|sessionStorage|document\.cookie|indexedDB)\b/');

        $found = [];

        foreach ($files as $file) {
            $path = 'resources/'.str_replace(base_path('resources').'/', '', $file->getPathname());
            $found[$path] = $file->getContents();
        }

        $this->assertEqualsCanonicalizing(array_keys(self::KNOWN), array_keys($found));

        $list = file_get_contents(app_path('Infrastructure/Cookies/BrowserList.php')).file_get_contents(app_path('Infrastructure/Cookies/CoreCookies.php'));

        foreach (self::KNOWN as $path => $key) {
            $this->assertStringContainsString($key, $found[$path], $path);
            $this->assertStringContainsString("'".$key, $list, $path);
        }
    }
}
