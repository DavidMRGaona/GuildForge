<?php

declare(strict_types=1);

namespace Tests\Unit\Testing;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Tests\Support\Testing\CompiledViewsFolder;

final class CompiledViewsFolderTest extends TestCase
{
    private string $shared;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shared = sys_get_temp_dir().'/compiled-views-'.bin2hex(random_bytes(8));
        mkdir($this->shared.'/paratest_2', 0755, true);
        touch($this->shared.'/shared.php');
        touch($this->shared.'/paratest_2/other.php');
    }

    protected function tearDown(): void
    {
        $this->delete($this->shared);

        parent::tearDown();
    }

    public function test_a_run_in_series_clears_the_shared_folder_and_keeps_using_it(): void
    {
        $this->assertNull(CompiledViewsFolder::prepare($this->shared, []));

        $this->assertFileDoesNotExist($this->shared.'/shared.php');
    }

    public function test_a_paratest_process_gets_a_folder_of_its_own(): void
    {
        $folder = CompiledViewsFolder::prepare($this->shared, ['TEST_TOKEN' => '1']);

        $this->assertSame($this->shared.'/paratest_1', $folder);
        $this->assertDirectoryExists($folder);
    }

    public function test_a_paratest_process_only_clears_its_own_folder(): void
    {
        mkdir($this->shared.'/paratest_1');
        touch($this->shared.'/paratest_1/stale.php');

        CompiledViewsFolder::prepare($this->shared, ['TEST_TOKEN' => '1']);

        $this->assertFileDoesNotExist($this->shared.'/paratest_1/stale.php');
        $this->assertFileExists($this->shared.'/shared.php');
        $this->assertFileExists($this->shared.'/paratest_2/other.php');
    }

    public function test_a_process_of_artisan_test_is_left_to_laravel(): void
    {
        $folder = CompiledViewsFolder::prepare($this->shared, ['TEST_TOKEN' => '1', 'LARAVEL_PARALLEL_TESTING' => '1']);

        $this->assertNull($folder);
        $this->assertDirectoryDoesNotExist($this->shared.'/paratest_1');
        $this->assertFileExists($this->shared.'/shared.php');
    }

    public function test_a_missing_shared_folder_is_not_a_problem_in_series(): void
    {
        $this->assertNull(CompiledViewsFolder::prepare($this->shared.'/missing', []));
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
