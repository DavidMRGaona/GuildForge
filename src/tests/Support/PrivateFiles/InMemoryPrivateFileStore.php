<?php

declare(strict_types=1);

namespace Tests\Support\PrivateFiles;

use App\Application\PrivateFiles\DTOs\StoredPrivateFileDTO;
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\PrivateFiles\PrivateFileKindDetector;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;

/**
 * The private file store in memory (core#1015), bound for every test by Tests\TestCase so no test reaches
 * Cloudinary. It refuses as the real store does: size, kind read from the bytes by the real detector,
 * malformed folders and paths, and writes while $impersonating. Released paths are kept in $released and
 * forgotten from $files at once (the real store deletes them only if no media source uses them).
 */
final class InMemoryPrivateFileStore implements PrivateFileStoreInterface
{
    /** @var array<string, array{contents: string, kind: PrivateFileKind}> */
    public array $files = [];

    /** @var list<string> paths released, in order */
    public array $released = [];

    /** Refuses writes and releases, as while impersonating */
    public bool $impersonating = false;

    /** Makes every call fail as an unreachable store would */
    public bool $unavailable = false;

    /**
     * @param  list<string>|null  $claimedFolders  folders a media source claims; null takes any well-formed folder
     */
    public function __construct(private readonly ?array $claimedFolders = null) {}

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

        if ($this->impersonating) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Impersonating);
        }

        if (! PrivateFileRules::isFolder($folder) || ($this->claimedFolders !== null && ! in_array($folder, $this->claimedFolders, true))) {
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

        $this->failIfUnavailable();

        return $this->put($folder, (string) file_get_contents($localPath), $kind);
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

        if ($this->impersonating) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Impersonating);
        }

        $this->released[] = $path;
        unset($this->files[$path]);
    }

    private function failIfUnavailable(): void
    {
        if ($this->unavailable) {
            throw PrivateFileUnavailableException::because('test store unavailable');
        }
    }
}
