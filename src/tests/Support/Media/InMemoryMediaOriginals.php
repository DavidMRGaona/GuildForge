<?php

declare(strict_types=1);

namespace Tests\Support\Media;

use App\Application\Media\DTOs\MediaAssetDTO;
use App\Application\Media\Services\MediaOriginalsInterface;
use App\Domain\Media\Exceptions\MediaCatalogUnavailableException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Bound for every test by Tests\TestCase, like InMemoryMediaCatalog: the real one downloads from
 * and uploads to Cloudinary.
 */
final class InMemoryMediaOriginals implements MediaOriginalsInterface
{
    /** @var array<string, string> Stored bytes by file id */
    public array $files = [];

    /** @var list<string> Ids read, in order */
    public array $reads = [];

    /** @var list<string> Ids overwritten, in order */
    public array $writes = [];

    /** @var array<string, int> How many more reads of a file fail */
    public array $failingReads = [];

    /** @var array<string, int> How many more overwrites of a file fail */
    public array $failingWrites = [];

    /** @var list<string> Ids whose reads are refused for good (a missing file) */
    public array $refusedReads = [];

    /** @var (Closure(MediaAssetDTO): void)|null Runs after every read, e.g. to delete the file meanwhile */
    public ?Closure $afterRead = null;

    /**
     * @param  InMemoryMediaCatalog|null  $catalog  Lists an overwritten file as the store now describes it
     */
    public function __construct(private readonly ?InMemoryMediaCatalog $catalog = null) {}

    /**
     * The ids read so far, which are then forgotten.
     *
     * @return list<string>
     */
    public function takeReads(): array
    {
        $reads = $this->reads;
        $this->reads = [];

        return $reads;
    }

    public function storeName(): string
    {
        return 'memory-cloud';
    }

    public function read(MediaAssetDTO $asset): string
    {
        $id = $asset->id->value;
        $this->reads[] = $id;
        $this->failIfAsked($this->failingReads, $id);

        if (in_array($id, $this->refusedReads, true)) {
            throw MediaCatalogUnavailableException::refused('test file refused');
        }

        $contents = $this->files[$id] ?? throw MediaCatalogUnavailableException::refused('test file missing');

        if ($this->afterRead instanceof Closure) {
            ($this->afterRead)($asset);
        }

        return $contents;
    }

    public function overwrite(MediaAssetDTO $asset, string $contents): MediaAssetDTO
    {
        $id = $asset->id->value;
        $this->failIfAsked($this->failingWrites, $id);
        $this->writes[] = $id;
        $this->files[$id] = $contents;

        $stored = new MediaAssetDTO(
            id: $asset->id,
            resourceType: $asset->resourceType,
            format: $asset->format,
            bytes: strlen($contents),
            width: $asset->width,
            height: $asset->height,
            uploadedAt: new DateTimeImmutable('2026-12-15 12:00:00', new DateTimeZone('UTC')),
        );

        if ($this->catalog instanceof InMemoryMediaCatalog) {
            $this->catalog->assets[$id] = $stored;
        }

        return $stored;
    }

    /**
     * @param  array<string, int>  $failures
     */
    private function failIfAsked(array &$failures, string $id): void
    {
        if (($failures[$id] ?? 0) > 0) {
            $failures[$id]--;

            throw MediaCatalogUnavailableException::because('test failure');
        }
    }
}
