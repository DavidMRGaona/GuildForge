<?php

declare(strict_types=1);

namespace Tests\Unit\Testing;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Tests\Support\Testing\ParatestProcessFiles;

final class ParatestProcessFilesTest extends TestCase
{
    private string $framework;

    protected function setUp(): void
    {
        parent::setUp();

        $this->framework = sys_get_temp_dir().'/paratest-files-'.bin2hex(random_bytes(8));
        mkdir($this->framework.'/views', 0755, true);
        mkdir($this->framework.'/testing/paratest_2/views', 0755, true);
        touch($this->framework.'/views/shared.php');
        touch($this->framework.'/testing/paratest_2/packages.php');
        touch($this->framework.'/testing/paratest_2/views/other.php');
    }

    protected function tearDown(): void
    {
        $this->delete($this->framework);

        parent::tearDown();
    }

    public function test_a_run_in_series_clears_the_shared_views_and_keeps_the_usual_paths(): void
    {
        $this->assertSame([], ParatestProcessFiles::prepare($this->framework, []));

        $this->assertFileDoesNotExist($this->framework.'/views/shared.php');
    }

    public function test_a_paratest_process_gets_its_own_views_and_manifests(): void
    {
        $own = $this->framework.'/testing/paratest_1';

        $this->assertSame([
            'VIEW_COMPILED_PATH' => $own.'/views',
            'APP_PACKAGES_CACHE' => $own.'/packages.php',
            'APP_SERVICES_CACHE' => $own.'/services.php',
        ], ParatestProcessFiles::prepare($this->framework, ['TEST_TOKEN' => '1']));

        $this->assertDirectoryExists($own.'/views');
    }

    public function test_a_paratest_process_starts_without_files_of_an_earlier_run(): void
    {
        $own = $this->framework.'/testing/paratest_1';
        mkdir($own.'/views', 0755, true);
        $stale = [$own.'/views/stale.php', $own.'/packages.php', $own.'/services.php'];
        array_map(touch(...), $stale);

        ParatestProcessFiles::prepare($this->framework, ['TEST_TOKEN' => '1']);

        foreach ($stale as $file) {
            $this->assertFileDoesNotExist($file);
        }
    }

    public function test_a_paratest_process_leaves_the_files_of_others_alone(): void
    {
        ParatestProcessFiles::prepare($this->framework, ['TEST_TOKEN' => '1']);

        $this->assertFileExists($this->framework.'/views/shared.php');
        $this->assertFileExists($this->framework.'/testing/paratest_2/packages.php');
        $this->assertFileExists($this->framework.'/testing/paratest_2/views/other.php');
    }

    public function test_a_process_of_artisan_test_is_left_to_laravel(): void
    {
        $variables = ParatestProcessFiles::prepare(
            $this->framework,
            ['TEST_TOKEN' => '1', 'LARAVEL_PARALLEL_TESTING' => '1'],
        );

        $this->assertSame([], $variables);
        $this->assertDirectoryDoesNotExist($this->framework.'/testing/paratest_1');
        $this->assertFileExists($this->framework.'/views/shared.php');
    }

    public function test_a_missing_views_folder_is_not_a_problem_in_series(): void
    {
        $this->assertSame([], ParatestProcessFiles::prepare($this->framework.'/missing', []));
    }

    private function delete(string $folder): void
    {
        /** @var \SplFileInfo $entry */
        foreach (new FilesystemIterator($folder) as $entry) {
            $entry->isDir() ? $this->delete($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($folder);
    }
}
