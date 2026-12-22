<?php

declare(strict_types=1);

namespace Tests\Support\PrivateFiles;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\PrivateFiles\DTOs\StoredPrivateFileDTO;
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\PrivateFiles\PrivateFileKindDetector;
use App\Infrastructure\PrivateFiles\PrivateImageCleaner;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * The private file store in memory (core#1015), bound for every test by Tests\TestCase so no test reaches
 * Cloudinary. It refuses as the real store does: size, kind read from the bytes by the real detector,
 * malformed folders and paths, a folder no visible media source claims (asked to the registry at each
 * call), and writes and releases while impersonating (asked to the impersonation context at each call, or
 * forced with $impersonating). Images are kept as the real store keeps them, cleaned and upright by the
 * same class (core#1025). A test that does not care about sources or impersonation turns those checks
 * off explicitly with $checksFolders / $checksImpersonation. Released paths are kept in $released and
 * forgotten from $files at once (the real store deletes them only if no media source uses them).
 */
final class InMemoryPrivateFileStore implements PrivateFileStoreInterface
{
    /** @var array<string, array{contents: string, kind: PrivateFileKind}> */
    public array $files = [];

    /** @var list<string> paths released, in order */
    public array $released = [];

    /** Refuses writes and releases, as while impersonating, whatever the impersonation context says */
    public bool $impersonating = false;

    /** Whether a folder must be claimed by a visible media source, as in the real store */
    public bool $checksFolders = true;

    /** Whether the impersonation context is asked, as in the real store */
    public bool $checksImpersonation = true;

    /** Makes every call fail as an unreachable store would */
    public bool $unavailable = false;

    /**
     * Puts a file straight in the store, as if it had been stored earlier.
     */
    public function put(string $folder, string $contents, PrivateFileKind $kind): StoredPrivateFileDTO
    {
        $path = $folder.Str::uuid()->toString();
        $this->files[$path] = ['contents' => $contents, 'kind' => $kind];

        return new StoredPrivateFileDTO($path, $kind, strlen($contents));
    }

    public function store(string $localPath, string $folder, array $accepted, int $maxBytes): StoredPrivateFileDTO
    {
        if ($accepted === [] || $maxBytes < 1 || $maxBytes > PrivateFileRules::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid kinds or maximum size.');
        }

        $this->assertNotImpersonating();

        if (! PrivateFileRules::isFolder($folder) || ($this->checksFolders && ! $this->isClaimed($folder))) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::FolderNotClaimed);
        }

        $bytes = is_file($localPath) ? filesize($localPath) : false;

        if ($bytes === false || $bytes === 0) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        if ($bytes > $maxBytes) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::TooLarge, maxBytes: $maxBytes);
        }

        $kind = (new PrivateFileKindDetector)->detect($localPath, $accepted);

        if (! $kind instanceof PrivateFileKind) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::KindNotAccepted, accepted: $accepted);
        }

        $contents = $kind->isImage()
            ? (new PrivateImageCleaner)->clean($localPath, $kind, $maxBytes)
            : (string) file_get_contents($localPath);

        $this->failIfUnavailable();

        return $this->put($folder, $contents, $kind);
    }

    public function open(string $path): StreamInterface
    {
        if (! PrivateFileRules::isPath($path)) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::InvalidPath);
        }

        $this->failIfUnavailable();

        if (! isset($this->files[$path])) {
            throw PrivateFileUnavailableException::because('download answered 404');
        }

        return Utils::streamFor($this->files[$path]['contents']);
    }

    public function release(string $path): void
    {
        if (! PrivateFileRules::isPath($path)) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::InvalidPath);
        }

        $this->assertNotImpersonating();

        $this->released[] = $path;
        unset($this->files[$path]);
    }

    private function assertNotImpersonating(): void
    {
        if ($this->impersonating || ($this->checksImpersonation && app(ImpersonationContextInterface::class)->isActive())) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Impersonating);
        }
    }

    /**
     * The same rule as the real store: a visible media source claims a file of the folder.
     */
    private function isClaimed(string $folder): bool
    {
        try {
            $source = app(MediaSourceRegistryInterface::class)->claimingSource(new MediaFileId($folder.Str::uuid()->toString()));

            return $source instanceof MediaUsageSourceInterface && ! $source->hidden();
        } catch (Throwable) {
            return false;
        }
    }

    private function failIfUnavailable(): void
    {
        if ($this->unavailable) {
            throw PrivateFileUnavailableException::because('test store unavailable');
        }
    }
}
