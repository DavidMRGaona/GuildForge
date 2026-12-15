<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Modules;

use App\Application\Modules\DTOs\PanelScriptDTO;
use App\Infrastructure\Modules\Services\ModulePanelScripts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Module scripts in the panel (core#946): each one only on the pages that ask for it, from the
 * module's build manifest; nothing, and one warning a day, when it cannot be loaded.
 */
final class ModulePanelScriptsTest extends TestCase
{
    private const string PAGE = 'Modules\\Inventory\\Filament\\Pages\\CreateItem';

    private const string OTHER_PAGE = 'Modules\\Inventory\\Filament\\Pages\\ListItems';

    private string $builds;

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builds = sys_get_temp_dir().'/panel-scripts-'.bin2hex(random_bytes(6));
        $this->hotFile = $this->builds.'/hot';
        File::ensureDirectoryExists($this->builds);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->builds);

        parent::tearDown();
    }

    public function test_a_script_is_loaded_on_a_page_that_asks_for_it(): void
    {
        $this->writeManifest('inventory', [
            'resources/js/panel/scanner.ts' => ['file' => 'Ab12Cd34.js', 'isEntry' => true],
        ]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);

        $this->assertSame(
            '<script type="module" src="/build/modules/inventory/Ab12Cd34.js"></script>',
            $scripts->tagsFor([self::PAGE]),
        );
    }

    public function test_a_script_is_left_out_of_every_other_page(): void
    {
        $this->writeManifest('inventory', [
            'resources/js/panel/scanner.ts' => ['file' => 'Ab12Cd34.js', 'isEntry' => true],
        ]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);

        $this->assertSame('', $scripts->tagsFor([self::OTHER_PAGE]));
        $this->assertSame('', $scripts->tagsFor([]));
    }

    public function test_a_resource_class_among_the_scopes_counts_as_the_page(): void
    {
        // Filament gives a resource page the page class and its resource as scopes
        $this->writeManifest('inventory', [
            'resources/js/panel/scanner.ts' => ['file' => 'Ab12Cd34.js', 'isEntry' => true],
        ]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', ['Modules\\Inventory\\Filament\\Resources\\ItemResource'])]);

        $this->assertStringContainsString(
            'Ab12Cd34.js',
            $scripts->tagsFor([self::PAGE, 'Modules\\Inventory\\Filament\\Resources\\ItemResource']),
        );
    }

    public function test_the_styles_a_script_imports_come_with_it(): void
    {
        $this->writeManifest('inventory', [
            'resources/js/panel/scanner.ts' => ['file' => 'Ab12Cd34.js', 'isEntry' => true, 'css' => ['assets/scanner-Ef56.css']],
        ]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);

        $this->assertSame(
            '<link rel="stylesheet" href="/build/modules/inventory/assets/scanner-Ef56.css">'
            .'<script type="module" src="/build/modules/inventory/Ab12Cd34.js"></script>',
            $scripts->tagsFor([self::PAGE]),
        );
    }

    public function test_a_script_asked_for_twice_is_loaded_once(): void
    {
        $this->writeManifest('inventory', [
            'resources/js/panel/scanner.ts' => ['file' => 'Ab12Cd34.js', 'isEntry' => true],
        ]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [
            new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE]),
            new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE, self::OTHER_PAGE]),
        ]);

        $this->assertSame(1, substr_count($scripts->tagsFor([self::PAGE, self::OTHER_PAGE]), '<script'));
    }

    public function test_scripts_of_several_modules_on_one_page_each_come_from_their_own_build(): void
    {
        $this->writeManifest('inventory', ['resources/js/panel/scanner.ts' => ['file' => 'Ab12Cd34.js']]);
        $this->writeManifest('memberships', ['resources/js/panel/card.ts' => ['file' => 'Gh78Ij90.js']]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);
        $scripts->register('memberships', [new PanelScriptDTO('resources/js/panel/card.ts', [self::PAGE])]);

        $tags = $scripts->tagsFor([self::PAGE]);

        $this->assertStringContainsString('/build/modules/inventory/Ab12Cd34.js', $tags);
        $this->assertStringContainsString('/build/modules/memberships/Gh78Ij90.js', $tags);
    }

    public function test_a_module_without_a_build_loads_nothing_and_warns_once(): void
    {
        $log = Log::spy();
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);

        $this->assertSame('', $scripts->tagsFor([self::PAGE]));
        $this->assertSame('', $scripts->tagsFor([self::PAGE]));

        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context === ['module' => 'inventory', 'entry' => 'resources/js/panel/scanner.ts', 'reason' => 'no_manifest'],
        );
    }

    public function test_a_script_missing_from_the_build_loads_nothing(): void
    {
        $log = Log::spy();
        $this->writeManifest('inventory', ['resources/js/pages/Items.vue' => ['file' => 'Kl12Mn34.js']]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);

        $this->assertSame('', $scripts->tagsFor([self::PAGE]));
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => ($context['reason'] ?? null) === 'not_built',
        );
    }

    public function test_an_unreadable_manifest_loads_nothing(): void
    {
        $log = Log::spy();
        File::ensureDirectoryExists($this->builds.'/inventory');
        File::put($this->builds.'/inventory/manifest.json', '{not json');
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);

        $this->assertSame('', $scripts->tagsFor([self::PAGE]));
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => ($context['reason'] ?? null) === 'unreadable_manifest',
        );
    }

    public function test_a_built_file_name_outside_the_module_build_is_never_loaded(): void
    {
        Log::spy();
        $this->writeManifest('inventory', [
            'resources/js/panel/scanner.ts' => ['file' => '../other-module/Ab12Cd34.js'],
            'resources/js/panel/remote.ts' => ['file' => 'https://example.com/x.js'],
        ]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [
            new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE]),
            new PanelScriptDTO('resources/js/panel/remote.ts', [self::PAGE]),
        ]);

        $this->assertSame('', $scripts->tagsFor([self::PAGE]));
    }

    /**
     * @param  list<string>  $pages
     */
    #[DataProvider('invalidDeclarations')]
    public function test_a_declaration_out_of_the_contract_is_left_out_with_a_warning(string $entry, array $pages, string $reason): void
    {
        $log = Log::spy();
        $this->writeManifest('inventory', [$entry => ['file' => 'Ab12Cd34.js']]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO($entry, $pages)]);

        $this->assertSame('', $scripts->tagsFor([self::PAGE]));
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => ($context['reason'] ?? null) === $reason,
        );
    }

    /**
     * @return array<string, array{string, list<string>, string}>
     */
    public static function invalidDeclarations(): array
    {
        return [
            'outside the panel folder' => ['resources/js/pages/Items.ts', [self::PAGE], 'invalid_entry'],
            'climbing out' => ['resources/js/panel/../pages/Items.ts', [self::PAGE], 'invalid_entry'],
            'not a TypeScript file' => ['resources/js/panel/Scanner.vue', [self::PAGE], 'invalid_entry'],
            'an absolute path' => ['/resources/js/panel/scanner.ts', [self::PAGE], 'invalid_entry'],
            'no page' => ['resources/js/panel/scanner.ts', [], 'no_pages'],
        ];
    }

    public function test_a_module_declaring_again_replaces_its_scripts(): void
    {
        $this->writeManifest('inventory', [
            'resources/js/panel/scanner.ts' => ['file' => 'Ab12Cd34.js'],
            'resources/js/panel/labels.ts' => ['file' => 'Op56Qr78.js'],
        ]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/labels.ts', [self::PAGE])]);

        $tags = $scripts->tagsFor([self::PAGE]);

        $this->assertStringNotContainsString('Ab12Cd34.js', $tags);
        $this->assertStringContainsString('Op56Qr78.js', $tags);
    }

    public function test_with_the_development_server_the_script_comes_from_its_sources(): void
    {
        File::put($this->hotFile, "http://localhost:5173\n");
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);

        $this->assertSame(
            '<script type="module" src="http://localhost:5173/modules/inventory/resources/js/panel/scanner.ts"></script>',
            $scripts->tagsFor([self::PAGE]),
        );
    }

    public function test_the_tags_are_escaped(): void
    {
        $this->writeManifest('inventory', [
            'resources/js/panel/scanner.ts' => ['file' => 'Ab"12<x>.js'],
        ]);
        $scripts = $this->scripts();
        $scripts->register('inventory', [new PanelScriptDTO('resources/js/panel/scanner.ts', [self::PAGE])]);

        $tags = $scripts->tagsFor([self::PAGE]);

        $this->assertStringNotContainsString('<x>', $tags);
        $this->assertStringNotContainsString('"12', $tags);
    }

    private function scripts(): ModulePanelScripts
    {
        return new ModulePanelScripts($this->builds, $this->hotFile);
    }

    /**
     * @param  array<string, array<string, mixed>>  $entries
     */
    private function writeManifest(string $module, array $entries): void
    {
        File::ensureDirectoryExists($this->builds.'/'.$module);
        File::put($this->builds.'/'.$module.'/manifest.json', (string) json_encode($entries));
    }
}
