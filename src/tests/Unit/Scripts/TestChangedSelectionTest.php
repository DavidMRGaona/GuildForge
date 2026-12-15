<?php

declare(strict_types=1);

namespace Tests\Unit\Scripts;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * scripts/test-changed.php, behind `make test-changed`: which tests each kind of change selects,
 * and which changes it flags as touching the base. Run on a small tree of its own with --dry-run.
 */
final class TestChangedSelectionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/test-changed-'.bin2hex(random_bytes(6));
        $this->write('phpunit.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit>
                <testsuites>
                    <testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
                    <testsuite name="Feature"><directory>tests/Feature</directory></testsuite>
                </testsuites>
            </phpunit>
            XML);
        $this->write('app/Infrastructure/Services/ClockService.php', <<<'PHP'
            <?php
            namespace App\Infrastructure\Services;
            final class ClockService implements \App\Application\Services\ClockServiceInterface, \Stringable
            {
            }
            PHP);
        $this->write('app/Domain/Clock.php', "<?php\nnamespace App\\Domain;\nfinal readonly class Clock {}\n");
        $this->write('app/Providers/ClockServiceProvider.php', "<?php\nnamespace App\\Providers;\nclass ClockServiceProvider {}\n");
        $this->write('tests/Unit/ClockServiceTest.php', '<?php // the class by its test name');
        $this->write('tests/Unit/UsesClockServiceTest.php', "<?php\nuse App\\Infrastructure\\Services\\ClockService;");
        $this->write('tests/Unit/AsksTheContainerTest.php', "<?php\n\$this->app->make(ClockServiceInterface::class);");
        $this->write('tests/Unit/ClockServiceFakeTest.php', "<?php\nuse App\\Infrastructure\\Services\\ClockServiceFake;");
        $this->write('tests/Unit/DomainClockTest.php', "<?php\nuse App\\Domain\\Clock;");
        $this->write('tests/Feature/PageTest.php', "<?php\n\$response->assertInertia(fn (\$page) => \$page->component('Home'));");
        $this->write('tests/Feature/Knowledge/GuideTest.php', '<?php // a help guide test');
        $this->write('tests/Feature/ScaffoldTest.php', "<?php\n\$stub = base_path('stubs/modules/model.stub');");
        $this->write('tests/Support/Helper.php', "<?php\nnamespace Tests\\Support;\nfinal class Helper {}\n");
        $this->write('tests/Fixtures/IgnoredTest.php', "<?php\nuse App\\Domain\\Clock;");
        $this->write('modules/tables/phpunit.xml', <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit>
                <testsuites><testsuite name="Unit"><directory>tests/Unit</directory></testsuite></testsuites>
            </phpunit>
            XML);
        $this->write('modules/tables/src/Services/TableService.php', "<?php\nnamespace Modules\\Tables\\Services;\nfinal class TableService {}\n");
        $this->write('modules/tables/src/TablesServiceProvider.php', "<?php\nnamespace Modules\\Tables;\nfinal class TablesServiceProvider {}\n");
        $this->write('modules/tables/tests/Unit/TableServiceTest.php', "<?php\nuse Modules\\Tables\\Services\\TableService;");
        $this->write('modules/tables/tests/Unit/TableCardTest.php', "<?php\n\$source = file_get_contents(__DIR__.'/../../resources/js/components/TableCard.vue');");
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->root);

        parent::tearDown();
    }

    public function test_a_class_selects_its_test_its_users_and_the_tests_that_ask_for_its_interface(): void
    {
        $this->assertSame([
            'test tests/Unit/AsksTheContainerTest.php',
            'test tests/Unit/ClockServiceTest.php',
            'test tests/Unit/UsesClockServiceTest.php',
        ], $this->select(['src/app/Infrastructure/Services/ClockService.php']));
    }

    public function test_a_class_name_does_not_match_a_longer_one(): void
    {
        $this->assertSame(['test tests/Unit/DomainClockTest.php'], $this->select(['src/app/Domain/Clock.php']));
    }

    public function test_a_deleted_class_is_looked_for_by_its_name(): void
    {
        $this->assertSame(
            ['test tests/Unit/DomainClockTest.php'],
            $this->select(['src/app/Domain/Gone.php', 'src/tests/Unit/DomainClockTest.php']),
        );
    }

    public function test_a_changed_test_selects_itself_and_files_outside_the_suites_are_never_selected(): void
    {
        $this->assertSame(['test tests/Feature/PageTest.php'], $this->select(['src/tests/Feature/PageTest.php']));
        $this->assertSame([], $this->select(['src/tests/Fixtures/IgnoredTest.php']));
    }

    public function test_the_front_end_selects_the_tests_that_read_it(): void
    {
        $this->assertSame([
            'test tests/Feature/PageTest.php',
            'front src/resources/js/pages/Home.vue',
        ], $this->select(['src/resources/js/pages/Home.vue']));
    }

    public function test_help_guides_and_stubs_select_their_tests(): void
    {
        $this->assertSame(['test tests/Feature/Knowledge/GuideTest.php'], $this->select(['src/resources/knowledge/es/site/x.md']));
        $this->assertSame(['test tests/Feature/ScaffoldTest.php'], $this->select(['src/stubs/modules/model.stub']));
    }

    public function test_documentation_selects_nothing(): void
    {
        $this->assertSame([], $this->select(['docs/deployment-guide.md', 'README.md']));
    }

    public function test_the_base_is_flagged_and_its_classes_still_select_their_tests(): void
    {
        $this->assertSame([
            'base src/app/Providers/ClockServiceProvider.php',
            'base src/config/app.php',
            'base src/database/migrations/2026_01_01_000001_x.php',
            'base src/composer.lock',
            'base Makefile',
        ], $this->select([
            'src/app/Providers/ClockServiceProvider.php',
            'src/config/app.php',
            'src/database/migrations/2026_01_01_000001_x.php',
            'src/composer.lock',
            'Makefile',
        ]));
        $this->assertContains('base src/tests/Support/Helper.php', $this->select(['src/tests/Support/Helper.php']));
    }

    public function test_a_module_reads_its_own_paths_and_tests(): void
    {
        $this->assertSame(
            ['test tests/Unit/TableServiceTest.php'],
            $this->select(['src/Services/TableService.php'], 'tables'),
        );
        $this->assertSame(
            ['test tests/Unit/TableCardTest.php', 'front resources/js/components/TableCard.vue'],
            $this->select(['resources/js/components/TableCard.vue'], 'tables'),
        );
        $this->assertSame(
            ['base src/TablesServiceProvider.php', 'base module.json'],
            $this->select(['src/TablesServiceProvider.php', 'module.json', 'README.md'], 'tables'),
        );
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function select(array $paths, ?string $module = null): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 3).'/scripts/test-changed.php', '--dry-run', '--root='.$this->root];
        if ($module !== null) {
            $command[] = '--module='.$module;
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fwrite($pipes[0], implode("\n", $paths)."\n");
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);

        return array_values(array_filter(explode("\n", $output), static fn (string $line): bool => $line !== ''));
    }

    private function write(string $path, string $contents): void
    {
        $file = $this->root.'/'.$path;
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $contents);
    }
}
