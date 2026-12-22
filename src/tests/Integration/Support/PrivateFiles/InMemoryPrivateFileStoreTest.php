<?php

declare(strict_types=1);

namespace Tests\Integration\Support\PrivateFiles;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use Tests\Support\Images\MetadataImageFixtures;
use Tests\Support\Media\FakeMediaSource;
use Tests\Support\PrivateFiles\InMemoryPrivateFileStore;
use Tests\Support\PrivateFiles\PrivateFileFixtures;
use Tests\TestCase;

/**
 * The private file store double refuses like the real one (core#1015), so a module that forgets its media
 * source or stores while impersonating fails in its own tests.
 */
final class InMemoryPrivateFileStoreTest extends TestCase
{
    use PrivateFileFixtures;

    private MediaSourceRegistryInterface $registry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = $this->app->make(MediaSourceRegistryInterface::class);
        $this->registry->clear();
    }

    protected function tearDown(): void
    {
        $this->removePrivateFileFixtures();

        parent::tearDown();
    }

    public function test_it_is_the_store_every_test_gets(): void
    {
        $this->assertSame(InMemoryPrivateFileStore::class, $this->app->get(PrivateFileStoreInterface::class)::class);
    }

    public function test_a_folder_a_visible_source_claims_is_taken(): void
    {
        $this->register(new FakeMediaSource('documents', ['documents/']));
        $store = new InMemoryPrivateFileStore;

        $stored = $store->store($this->pdfFixture(), 'documents/', [PrivateFileKind::Pdf], 1024);

        $this->assertArrayHasKey($stored->path, $store->files);
    }

    public function test_a_photo_is_kept_clean_and_upright_as_in_the_real_store(): void
    {
        $this->register(new FakeMediaSource('documents', ['documents/']));
        $store = new InMemoryPrivateFileStore;

        $stored = $store->store($this->jpegFixture(orientation: 6), 'documents/', [PrivateFileKind::Jpeg], 1024 * 1024);

        $contents = $store->files[$stored->path]['contents'];
        $this->assertSame(PrivateFileKind::Jpeg, $stored->kind);
        $this->assertSame(strlen($contents), $stored->bytes);
        $this->assertNoImageMetadata($contents);
        $size = getimagesizefromstring($contents);
        $this->assertIsArray($size);
        $this->assertSame([MetadataImageFixtures::HEIGHT, MetadataImageFixtures::WIDTH], [$size[0], $size[1]]);
    }

    public function test_a_damaged_photo_is_refused_as_in_the_real_store(): void
    {
        $this->register(new FakeMediaSource('documents', ['documents/']));

        $this->assertRefused(PrivateFileRefusal::UnreadableImage, fn () => (new InMemoryPrivateFileStore)->store($this->fixture("\xFF\xD8\xFF\x00damaged"), 'documents/', [PrivateFileKind::Jpeg], 1024));
    }

    public function test_a_folder_no_source_claims_is_refused(): void
    {
        $this->assertRefused(PrivateFileRefusal::FolderNotClaimed, fn () => (new InMemoryPrivateFileStore)->store($this->pdfFixture(), 'documents/', [PrivateFileKind::Pdf], 1024));
    }

    public function test_a_folder_of_a_hidden_source_is_refused(): void
    {
        $this->register(new FakeMediaSource('documents', ['documents/'], hidden: true));

        $this->assertRefused(PrivateFileRefusal::FolderNotClaimed, fn () => (new InMemoryPrivateFileStore)->store($this->pdfFixture(), 'documents/', [PrivateFileKind::Pdf], 1024));
    }

    public function test_storing_and_releasing_are_refused_while_impersonating(): void
    {
        $this->register(new FakeMediaSource('documents', ['documents/']));
        $impersonation = $this->createStub(ImpersonationContextInterface::class);
        $impersonation->method('isActive')->willReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $impersonation);
        $store = new InMemoryPrivateFileStore;
        $path = $store->put('documents/', '%PDF-1.4', PrivateFileKind::Pdf)->path;

        $this->assertRefused(PrivateFileRefusal::Impersonating, fn () => $store->store($this->pdfFixture(), 'documents/', [PrivateFileKind::Pdf], 1024));
        $this->assertRefused(PrivateFileRefusal::Impersonating, fn () => $store->release($path));
        // Reading changes nothing
        $this->assertSame('%PDF-1.4', (string) $store->open($path));
    }

    public function test_the_checks_can_be_turned_off_explicitly(): void
    {
        $impersonation = $this->createStub(ImpersonationContextInterface::class);
        $impersonation->method('isActive')->willReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $impersonation);
        $store = new InMemoryPrivateFileStore;
        $store->checksFolders = false;
        $store->checksImpersonation = false;

        $stored = $store->store($this->pdfFixture(), 'documents/', [PrivateFileKind::Pdf], 1024);
        $store->release($stored->path);

        $this->assertSame([$stored->path], $store->released);
    }

    private function register(FakeMediaSource $source): void
    {
        $alias = 'test.private-files.'.$source->type();
        $this->app->instance($alias, $source);
        /** @var class-string $alias */
        $this->registry->register($alias);
    }

    private function assertRefused(PrivateFileRefusal $reason, callable $call): void
    {
        try {
            $call();
            $this->fail('The store should have refused');
        } catch (PrivateFileRefusedException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }
}
