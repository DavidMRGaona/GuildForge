<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\Services;

use App\Application\Modules\DTOs\PanelScriptDTO;
use App\Application\Modules\Services\ModulePanelScriptsInterface;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Loads module scripts in the admin panel from each module's Vite manifest
 * (`public/build/modules/<module>/manifest.json`), or from the development server while
 * `public/hot` exists, only on the pages that ask for them (core#946).
 */
final class ModulePanelScripts implements ModulePanelScriptsInterface
{
    /** A module entry the panel may load: a TypeScript file under resources/js/panel/ */
    private const string ENTRY_PATTERN = '#^resources/js/panel/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\.ts$#';

    /** A built file inside the module's own build folder */
    private const string FILE_PATTERN = '#^(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.(?:js|css)$#';

    /** @var array<string, list<PanelScriptDTO>> */
    private array $scripts = [];

    /** @var array<string, array<string, mixed>|null> manifests read in this process, by module */
    private array $manifests = [];

    private readonly DailyWarnings $warnings;

    /**
     * @param  string  $builds  the folder holding each module's build (`public/build/modules`)
     * @param  string  $hotFile  Vite's `public/hot`, present while the development server runs
     */
    public function __construct(
        private readonly string $builds,
        private readonly string $hotFile,
    ) {
        $this->warnings = new DailyWarnings('modules:panel-scripts:warned:', static fn () => Cache::store());
    }

    public function register(string $moduleName, array $scripts): void
    {
        $accepted = [];
        foreach ($scripts as $script) {
            $reason = $this->refusal($script);
            if ($reason !== null) {
                $this->warn($moduleName, $script->entry, $reason);

                continue;
            }
            $accepted[] = $script;
        }

        $this->scripts[$moduleName] = $accepted;
        unset($this->manifests[$moduleName]);
    }

    public function tagsFor(array $scopes): string
    {
        $scopes = array_filter($scopes, is_string(...));
        if ($scopes === []) {
            return '';
        }

        $tags = [];
        foreach ($this->scripts as $module => $scripts) {
            foreach ($scripts as $script) {
                if (array_intersect($script->pages, $scopes) === []) {
                    continue;
                }
                foreach ($this->tagsOf($module, $script->entry) as $tag) {
                    $tags[$tag] = true;
                }
            }
        }

        return implode('', array_keys($tags));
    }

    private function refusal(PanelScriptDTO $script): ?string
    {
        if (preg_match(self::ENTRY_PATTERN, $script->entry) !== 1) {
            return 'invalid_entry';
        }

        $pages = array_filter($script->pages, static fn (string $page): bool => $page !== '');

        return $pages === [] ? 'no_pages' : null;
    }

    /**
     * @return list<string>
     */
    private function tagsOf(string $module, string $entry): array
    {
        $server = $this->developmentServer();
        if ($server !== null) {
            return [$this->script($server.'/modules/'.$module.'/'.$entry)];
        }

        $manifest = $this->manifest($module, $entry);
        if ($manifest === null) {
            return [];
        }

        $chunk = $manifest[$entry] ?? null;
        $file = is_array($chunk) ? ($chunk['file'] ?? null) : null;
        if (! is_string($file)) {
            $this->warn($module, $entry, 'not_built');

            return [];
        }
        if (! $this->isOwnFile($file)) {
            $this->warn($module, $entry, 'invalid_file');

            return [];
        }

        $tags = [];
        $styles = $chunk['css'] ?? [];
        foreach (is_array($styles) ? $styles : [] as $style) {
            if (is_string($style) && $this->isOwnFile($style)) {
                $tags[] = sprintf('<link rel="stylesheet" href="%s">', e($this->builtUrl($module, $style)));
            }
        }
        $tags[] = $this->script($this->builtUrl($module, $file));

        return $tags;
    }

    private function script(string $url): string
    {
        return sprintf('<script type="module" src="%s"></script>', e($url));
    }

    private function builtUrl(string $module, string $file): string
    {
        return '/build/modules/'.$module.'/'.$file;
    }

    private function isOwnFile(string $file): bool
    {
        return preg_match(self::FILE_PATTERN, $file) === 1 && ! in_array('..', explode('/', $file), true);
    }

    private function developmentServer(): ?string
    {
        if (! is_file($this->hotFile)) {
            return null;
        }

        $url = rtrim(trim((string) @file_get_contents($this->hotFile)), '/');

        return preg_match('#^https?://[^\s"\'<>]+$#', $url) === 1 ? $url : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function manifest(string $module, string $entry): ?array
    {
        if (! array_key_exists($module, $this->manifests)) {
            $this->manifests[$module] = $this->readManifest($module);
        }

        $manifest = $this->manifests[$module];
        if ($manifest === null) {
            $path = $this->builds.'/'.$module.'/manifest.json';
            $this->warn($module, $entry, is_file($path) ? 'unreadable_manifest' : 'no_manifest');
        }

        return $manifest;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifest(string $module): ?array
    {
        $path = $this->builds.'/'.$module.'/manifest.json';
        if (! is_file($path)) {
            return null;
        }

        try {
            $manifest = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($manifest) ? $manifest : null;
    }

    private function warn(string $module, string $entry, string $reason): void
    {
        $this->warnings->warn(
            $module.'|'.$entry.'|'.$reason,
            'Module panel script left out',
            ['module' => $module, 'entry' => $entry, 'reason' => $reason],
        );
    }
}
