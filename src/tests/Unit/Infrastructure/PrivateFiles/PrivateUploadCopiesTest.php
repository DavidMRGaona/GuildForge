<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PrivateFiles;

use App\Infrastructure\PrivateFiles\PrivateUploadCopies;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\Process\Process;
use Tests\Support\PrivateFiles\FaultyUpload;
use Tests\Support\PrivateFiles\PrivateCopiesFolder;
use Tests\Support\PrivateFiles\PrivateFileFixtures;
use Tests\TestCase;

final class PrivateUploadCopiesTest extends TestCase
{
    use PrivateCopiesFolder;
    use PrivateFileFixtures;

    protected function tearDown(): void
    {
        $this->removePrivateFileFixtures();
        $this->removePrivateCopiesFolder();

        parent::tearDown();
    }

    public function test_a_copy_holds_the_file_and_is_readable_by_the_site_alone(): void
    {
        $source = $this->pdfFixture();

        $copy = $this->copies()->create($source);

        $this->assertIsString($copy);
        $this->assertSame($this->privateCopiesFolder(), dirname($copy));
        $this->assertFileEquals($source, $copy);
        $this->assertSame(0600, (int) fileperms($copy) & 0777);
    }

    public function test_deleting_a_copy_removes_it(): void
    {
        $copies = $this->copies();
        $copy = (string) $copies->create($this->pdfFixture());

        $copies->delete($copy);

        $this->assertSame([], $this->leftInPrivateCopiesFolder());
    }

    /**
     * A queue worker makes copies for hours: each one must leave the list the shutdown goes through.
     */
    public function test_no_copy_stays_pending_once_it_is_gone(): void
    {
        $copies = $this->copies();
        $made = [
            (string) $copies->create($this->pdfFixture()),
            (string) $copies->create($this->pdfFixture()),
            (string) $copies->create($this->pdfFixture()),
        ];
        $this->assertSame($made, array_values(array_intersect($this->pending(), $made)));

        foreach ($made as $copy) {
            $copies->delete($copy);
        }

        $this->assertNull($copies->create(FaultyUpload::breaksOffMidway()));
        $this->assertSame([], array_filter(
            $this->pending(),
            fn (string $copy): bool => str_starts_with($copy, $this->privateCopiesFolder()),
        ));
    }

    #[DataProvider('faultyUploads')]
    public function test_a_copy_that_fails_or_is_left_halfway_is_not_given_and_leaves_nothing(string $upload): void
    {
        $this->assertNull($this->copies()->create($upload));
        $this->assertSame([], $this->leftInPrivateCopiesFolder());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function faultyUploads(): array
    {
        return [
            'it cannot be opened' => [FaultyUpload::cannotBeOpened()],
            'it breaks off midway' => [FaultyUpload::breaksOffMidway()],
        ];
    }

    /**
     * A fatal error skips every `finally`: only what runs on shutdown is left to delete the copy.
     */
    public function test_a_copy_goes_when_the_process_ends_with_a_fatal_error(): void
    {
        $process = new Process([
            PHP_BINARY,
            '-d', 'memory_limit=32M',
            '-r', <<<'PHP'
                require $argv[1];
                $copy = (new App\Infrastructure\PrivateFiles\PrivateUploadCopies($argv[2]))->create($argv[3]);
                echo is_string($copy) && is_file($copy) ? "copied\n" : "not copied\n";
                str_repeat('x', 64 * 1024 * 1024);
                echo "still alive\n";
                PHP,
            base_path('vendor/autoload.php'),
            $this->privateCopiesFolder(),
            $this->pdfFixture(),
        ]);
        $process->run();

        $this->assertStringContainsString('Allowed memory size', $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString("copied\n", $process->getOutput());
        $this->assertStringNotContainsString('still alive', $process->getOutput());
        $this->assertSame([], $this->leftInPrivateCopiesFolder());
    }

    public function test_pruning_deletes_the_old_copies_that_were_left_behind(): void
    {
        // Made by the class itself: what tempnam() names it on this platform is what pruning must know
        $copy = (string) $this->copies()->create($this->pdfFixture());
        touch($copy, time() - 3601);

        $this->assertSame(['deleted' => 1, 'failed' => 0], $this->copies()->prune(time() - 3600));
        $this->assertSame([], $this->leftInPrivateCopiesFolder());
    }

    public function test_pruning_leaves_a_recent_copy_that_may_be_in_use(): void
    {
        $copy = (string) $this->copies()->create($this->pdfFixture());
        touch($copy, time() - 3500);

        $this->assertSame(['deleted' => 0, 'failed' => 0], $this->copies()->prune(time() - 3600));
        $this->assertFileExists($copy);
    }

    #[DataProvider('otherNames')]
    public function test_pruning_touches_no_file_the_store_did_not_name(string $name): void
    {
        $path = $this->privateCopiesFolder().'/'.$name;
        file_put_contents($path, 'somebody else\'s');
        touch($path, time() - 86400);

        $this->assertSame(['deleted' => 0, 'failed' => 0], $this->copies()->prune(time() - 3600));
        $this->assertFileExists($path);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherNames(): array
    {
        return [
            'another prefix' => ['livewire-tmp-a1B2c3'],
            'a longer prefix' => ['private-uploads-a1B2c3'],
            'the prefix inside the name' => ['old-private-upload-a1B2c3'],
            'an extension' => ['private-upload-a1B2c3.pdf'],
            'a shorter ending' => ['private-upload-a1B2c'],
            'something after the ending' => ['private-upload-a1B2c3-old'],
            'the bare prefix' => ['private-upload-'],
        ];
    }

    public function test_pruning_never_follows_nor_deletes_a_link(): void
    {
        $target = $this->fixture('kept');
        touch($target, time() - 86400);
        $link = $this->privateCopiesFolder().'/private-upload-a1B2c3';
        symlink($target, $link);

        $this->assertSame(['deleted' => 0, 'failed' => 0], $this->copies()->prune(time() + 60));
        $this->assertTrue(is_link($link));
        $this->assertFileExists($target);
    }

    public function test_pruning_leaves_folders_alone(): void
    {
        $folder = $this->privateCopiesFolder().'/private-upload-a1B2c3';
        mkdir($folder);

        $this->assertSame(['deleted' => 0, 'failed' => 0], $this->copies()->prune(time() + 60));
        $this->assertDirectoryExists($folder);
    }

    public function test_a_folder_that_cannot_be_listed_is_told_apart_from_an_empty_one(): void
    {
        $this->assertNull((new PrivateUploadCopies($this->privateCopiesFolder().'/missing'))->prune(time()));
    }

    public function test_without_a_folder_given_the_copies_go_to_the_systems_temporary_one(): void
    {
        $copies = new PrivateUploadCopies;
        $copy = (string) $copies->create($this->pdfFixture());

        try {
            $this->assertSame(realpath(sys_get_temp_dir()), realpath(dirname($copy)));
        } finally {
            $copies->delete($copy);
        }
    }

    /**
     * @return list<string> the copies the process would delete on shutdown
     */
    private function pending(): array
    {
        $pending = (new ReflectionClass(PrivateUploadCopies::class))->getStaticPropertyValue('pending');
        $this->assertIsArray($pending);

        return array_map(strval(...), array_keys($pending));
    }

    private function copies(): PrivateUploadCopies
    {
        return new PrivateUploadCopies($this->privateCopiesFolder());
    }
}
