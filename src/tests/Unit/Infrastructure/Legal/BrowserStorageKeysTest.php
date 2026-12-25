<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Legal;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * The cookie policy lists what the site keeps in the browser (BrowserList::ofTheCore(), core#1307). A file
 * of the core or of Filament that starts using cookies, `localStorage` or `sessionStorage`, or a new key in
 * one that already did, fails here until the list says it. The libraries of the site's pages are checked by
 * `browserStorageLibraries.spec.ts`.
 */
final class BrowserStorageKeysTest extends TestCase
{
    private const string STORAGE = '/\b(?:localStorage|sessionStorage|indexedDB)\b|document\.cookie|\$persist\b/';

    /**
     * Every use of a file, as written there, with the key it means as BrowserList or CoreCookies names it.
     *
     * @var array<string, array<string, string>>
     */
    private const array CORE = [
        'resources/js/composables/useMailPreferencesView.ts' => ['STORAGE_KEY' => 'mail-preferences-view'],
        'resources/js/stores/useAppStore.ts' => ["'themeMode'" => 'themeMode'],
        'resources/js/utils/analytics/errors.ts' => ['STORAGE_KEY' => 'usage-analytics-errors'],
        'resources/js/utils/analytics/search.ts' => ['SEEN_KEY' => 'usage-searches-seen'],
        'resources/js/utils/csrf.ts' => ['document.cookie' => 'XSRF-TOKEN'],
        'resources/js/utils/webPush.ts' => ['syncedKey(userId)' => 'webPush.synced:'],
        'resources/views/app.blade.php' => ["'themeMode'" => 'themeMode'],
        'resources/views/filament/components/expand-active-navigation-group.blade.php' => ['key' => 'filament:sidebar:collapsed_groups'],
    ];

    /** Files of Filament that keep something, all under `filament:*` or `filament.notifications.redirect` */
    private const array FILAMENT = [
        'filament/resources/js/dark-mode.js' => 'filament:theme:mode',
        'filament/resources/js/stores/sidebar.js' => 'filament:sidebar:',
        'filament/resources/views/components/layout/base.blade.php' => 'filament:theme:mode',
        'filament/resources/views/components/theme-switcher/index.blade.php' => 'filament:theme:mode',
        'filament/resources/views/livewire/sidebar.blade.php' => 'filament:sidebar:',
        // The copy of its Markdown editor saves drafts only with `autosave`, which Filament does not turn on
        'forms/resources/js/components/markdown-editor/EasyMDE.js' => 'smde_',
        // The key comes from the builder and the repeater: `filament:builder:collapsed:…`
        'forms/resources/js/utilities/collapsible-item.js' => 'collapseKey',
        'notifications/resources/js/components/notifications.js' => 'filament.notifications.redirect',
        // Only names it among the helpers of Alpine
        'schemas/resources/js/components/component.js' => "'\$persist'",
        'support/resources/views/components/section/index.blade.php' => 'filament:section:',
    ];

    #[Test]
    public function every_key_the_core_uses_is_known_and_listed(): void
    {
        $uses = [];

        foreach ($this->filesWithStorage([base_path('resources/js'), base_path('resources/views')]) as $path => $contents) {
            preg_match_all('/\.(?:get|set|remove)Item\(\s*((?:[^,()]|\([^()]*\))+)/', $contents, $items);
            preg_match_all('/document\.cookie|indexedDB|\$persist\b/', $contents, $others);
            $keys = array_values(array_unique([...array_map(trim(...), $items[1]), ...$others[0]]));
            sort($keys);
            $uses['resources/'.substr($path, strlen(base_path('resources')) + 1)] = $keys;
        }

        $this->assertEqualsCanonicalizing(array_keys(self::CORE), array_keys($uses));

        $listed = $this->listedKeys();

        foreach (self::CORE as $path => $known) {
            $this->assertSame(array_keys($known), $uses[$path], $path);

            foreach ($known as $key) {
                $this->assertStringContainsString($key, (string) file_get_contents(base_path($path)), $path);
                $this->assertTrue($this->isListed($key, $listed), $path.' keeps '.$key.', which the cookie policy does not list.');
            }
        }
    }

    #[Test]
    public function every_file_of_the_panel_library_that_keeps_something_is_known(): void
    {
        $root = base_path('vendor/filament');
        $found = $this->filesWithStorage(array_values(array_filter((array) glob($root.'/*/resources', GLOB_ONLYDIR))));
        $files = [];

        foreach ($found as $path => $contents) {
            $files[substr($path, strlen($root) + 1)] = $contents;
        }

        $this->assertEqualsCanonicalizing(array_keys(self::FILAMENT), array_keys($files));

        foreach (self::FILAMENT as $path => $key) {
            $this->assertStringContainsString($key, $files[$path], $path);

            if (str_starts_with($key, 'filament')) {
                $this->assertTrue($this->isListed($key, $this->listedKeys()), $key);
            }
        }
    }

    /**
     * @param  list<string>  $folders
     * @return array<string, string> path => contents
     */
    private function filesWithStorage(array $folders): array
    {
        $files = [];

        foreach (Finder::create()->files()->in($folders)->name(['*.ts', '*.vue', '*.js', '*.php'])->notPath('__tests__')->contains(self::STORAGE) as $file) {
            // A comment that names the storage keeps nothing
            $code = (string) preg_replace('/^\s*(?:\*|\/\/|\/\*).*$/m', '', $file->getContents());

            if (preg_match(self::STORAGE, $code) === 1) {
                $files[$file->getPathname()] = $code;
            }
        }

        return $files;
    }

    /**
     * @return list<string> the names BrowserList and CoreCookies write
     */
    private function listedKeys(): array
    {
        preg_match_all("/(?:item|cookie)\\(\\s*'([^']+)',/", file_get_contents(app_path('Infrastructure/Cookies/BrowserList.php')).file_get_contents(app_path('Infrastructure/Cookies/CoreCookies.php')), $names);

        return $names[1];
    }

    /**
     * @param  list<string>  $listed
     */
    private function isListed(string $key, array $listed): bool
    {
        return array_any($listed, static fn (string $name): bool => $name === $key
            || (str_ends_with($name, '*') && str_starts_with($key, substr($name, 0, -1))));
    }
}
