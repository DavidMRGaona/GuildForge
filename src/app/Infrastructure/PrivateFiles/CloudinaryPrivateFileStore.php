<?php

declare(strict_types=1);

namespace App\Infrastructure\PrivateFiles;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\PrivateFiles\DTOs\StoredPrivateFileDTO;
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\Media\Enums\MediaDeliveryType;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\Media\Jobs\ReleaseMediaFileJob;
use Closure;
use Cloudinary\Cloudinary;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * The private file store on Cloudinary (core#1015): `raw` resources with the `private` delivery type, so
 * an address without a signature answers 401. Cloudinary's upload answer carries an address signed for
 * ever (`secure_url`): it is never kept, logged nor handed out. Files are read through the download API
 * with an address signed for a few minutes, which Cloudinary's block on delivering PDF and ZIP files on
 * free plans does not affect. Neither that address nor any exception that may name it (a failed download,
 * a refused upload) leaves this class: failures carry only their class and the HTTP status.
 *
 * Images (core#1025) are `raw` too: Cloudinary opens the transformed versions of a private `image` to anybody
 * by default, and a raw file has none. Only a copy without metadata is sent (PrivateImageCleaner).
 *
 * What is checked is what is sent, always from a temporary copy named without extension (core#1146):
 * Cloudinary's client sends the local file's name, and for a raw file Cloudinary adds its extension to the
 * id, or refuses the file (`.bin`, as Livewire names its uploads).
 *
 * The client is built on first use, like the media catalog's: without valid settings only these calls fail.
 */
final class CloudinaryPrivateFileStore implements PrivateFileStoreInterface
{
    public const string RESOURCE_TYPE = 'raw';

    /** What an upload answer may name, to undo an upload the store did not ask for */
    private const array KNOWN_DELIVERY_TYPES = ['upload', 'private', 'authenticated'];

    private const array KNOWN_RESOURCE_TYPES = ['raw', 'image', 'video'];

    private const int DOWNLOAD_TIMEOUT_SECONDS = 60;

    private ?Cloudinary $client = null;

    /**
     * @param  Closure(): Cloudinary  $cloudinary
     */
    public function __construct(
        private readonly Closure $cloudinary,
        private readonly MediaFileIdResolverInterface $resolver,
        private readonly MediaSourceRegistryInterface $registry,
        private readonly ImpersonationContextInterface $impersonation,
        private readonly HttpFactory $http,
        private readonly PrivateFileKindDetector $detector,
        private readonly PrivateImageCleaner $images,
    ) {}

    public function store(string $localPath, string $folder, array $accepted, int $maxBytes): StoredPrivateFileDTO
    {
        if ($accepted === []) {
            throw new InvalidArgumentException('A module must accept at least one kind of private file.');
        }

        if ($maxBytes < 1 || $maxBytes > PrivateFileRules::MAX_BYTES) {
            throw new InvalidArgumentException('The maximum size of a private file must be between 1 byte and '.PrivateFileRules::MAX_BYTES.' bytes.');
        }

        $this->assertNotImpersonating();
        $this->prefix(); // refused before the file is read
        $path = $this->newPath($folder);
        $this->checkedSize($localPath, $maxBytes); // refused before it is copied
        $copy = $this->temporaryCopy($localPath);

        try {
            $bytes = $this->checkedSize($copy, $maxBytes);
            $kind = $this->detector->detect($copy, $accepted);

            if (! $kind instanceof PrivateFileKind) {
                throw new PrivateFileRefusedException(PrivateFileRefusal::KindNotAccepted, accepted: $accepted);
            }

            if ($kind->isImage()) {
                $clean = $this->images->clean($copy, $kind, $maxBytes);
                $bytes = strlen($clean);

                if (@file_put_contents($copy, $clean) !== $bytes) {
                    throw $this->unavailable('the clean copy could not be written');
                }
            }

            return $this->upload($copy, $path, $kind, $bytes);
        } finally {
            @unlink($copy);
        }
    }

    /**
     * Sends the file as a private raw resource under the site's prefix.
     *
     * @param  string  $localPath  the store's own copy: its name reaches Cloudinary, so it has no extension
     */
    private function upload(string $localPath, string $path, PrivateFileKind $kind, int $bytes): StoredPrivateFileDTO
    {
        $publicId = $this->publicId($path);

        try {
            $answer = $this->client()->uploadApi()->upload($localPath, [
                'public_id' => $publicId,
                'resource_type' => self::RESOURCE_TYPE,
                'type' => MediaDeliveryType::Private->value,
                'overwrite' => false,
                'asset_folder' => dirname($publicId),
            ])->getArrayCopy();
        } catch (Throwable $e) {
            throw $this->unavailable('upload failed', $e);
        }

        if (($answer['public_id'] ?? null) !== $publicId
            || ($answer['resource_type'] ?? null) !== self::RESOURCE_TYPE
            || ($answer['type'] ?? null) !== MediaDeliveryType::Private->value) {
            // Whatever Cloudinary kept may be public and is unknown to the library: it must not stay
            $this->undo($answer, $publicId, $path);

            throw $this->unavailable('the upload answer is not the private file asked for');
        }

        return new StoredPrivateFileDTO($path, $kind, $bytes);
    }

    public function open(string $path): StreamInterface
    {
        $publicId = $this->publicId($path);

        try {
            $url = $this->client()->uploadApi()->privateDownloadUrl($publicId, '', [
                'resource_type' => self::RESOURCE_TYPE,
                'type' => MediaDeliveryType::Private->value,
                'expires_at' => time() + PrivateFileRules::READ_URL_SECONDS,
            ]);
            $response = $this->http
                ->timeout(self::DOWNLOAD_TIMEOUT_SECONDS)
                ->withOptions(['stream' => true])
                ->get($url);
        } catch (Throwable $e) {
            throw $this->unavailable('download failed', $e, $path);
        }

        if (! $response->successful()) {
            // The account may refuse the file (a missing one, or a delivery setting): the reason says which
            Log::warning('[PrivateFiles] The store refused to hand over a private file.', [
                'path' => $path,
                'status' => $response->status(),
                'reason' => mb_substr((string) $response->header('X-Cld-Error'), 0, 200),
            ]);

            throw PrivateFileUnavailableException::because('download answered '.$response->status());
        }

        return $response->toPsrResponse()->getBody();
    }

    public function release(string $path): void
    {
        $id = new MediaFileId($this->checkedPath($path));
        $this->assertNotImpersonating();
        $actorId = Auth::id();

        ReleaseMediaFileJob::dispatch(
            $id->value,
            self::RESOURCE_TYPE,
            is_string($actorId) && $actorId !== '' ? $actorId : null,
            MediaDeliveryType::Private->value,
        )->afterCommit();
    }

    /**
     * Deletes, as best it can, what an upload left that is not the private file asked for, as Cloudinary
     * described it: a file kept public, or under another id, would be readable by its address and never
     * listed nor released. A failure leaves a warning with the path, never the answer's address.
     *
     * @param  array<array-key, mixed>  $answer
     */
    private function undo(array $answer, string $publicId, string $path): void
    {
        $answeredId = $answer['public_id'] ?? null;
        $deliveryType = $answer['type'] ?? null;
        $resourceType = $answer['resource_type'] ?? null;

        try {
            $this->client()->uploadApi()->destroy(
                // Only an id of this site is ever deleted
                is_string($answeredId) && str_starts_with($answeredId, $this->prefix().'/') ? $answeredId : $publicId,
                [
                    'resource_type' => in_array($resourceType, self::KNOWN_RESOURCE_TYPES, true) ? $resourceType : self::RESOURCE_TYPE,
                    'type' => in_array($deliveryType, self::KNOWN_DELIVERY_TYPES, true) ? $deliveryType : MediaDeliveryType::Private->value,
                    'invalidate' => true,
                ],
            );
        } catch (Throwable $e) {
            Log::warning('[PrivateFiles] An upload the store did not ask for could not be undone; it may remain in the store.', [
                'path' => $path,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * The size of a local file that can be read and is within the maximum.
     */
    private function checkedSize(string $localPath, int $maxBytes): int
    {
        clearstatcache(true, $localPath);
        $bytes = is_file($localPath) && is_readable($localPath) ? filesize($localPath) : false;

        if ($bytes === false || $bytes === 0) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Unreadable);
        }

        if ($bytes > $maxBytes) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::TooLarge, maxBytes: $maxBytes);
        }

        return $bytes;
    }

    /**
     * The file in one of the store's own, readable by the site alone and named at random without extension.
     * The caller deletes it.
     */
    private function temporaryCopy(string $localPath): string
    {
        $copy = @tempnam(sys_get_temp_dir(), 'private-upload-');

        if ($copy === false) {
            throw $this->unavailable('the temporary copy could not be written');
        }

        if (! @copy($localPath, $copy)) {
            @unlink($copy);

            throw $this->unavailable('the temporary copy could not be written');
        }

        return $copy;
    }

    /**
     * A new path under a folder a visible media source claims, so the library lists and keeps the file. Any
     * doubt about the claim refuses it: an unclaimed file, or one of a hidden source (avatars), could never
     * be deleted.
     */
    private function newPath(string $folder): string
    {
        if (! PrivateFileRules::isFolder($folder)) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::FolderNotClaimed);
        }

        $path = $folder.Str::uuid()->toString();

        try {
            $source = $this->registry->claimingSource(new MediaFileId($path));
            $claimed = $source instanceof MediaUsageSourceInterface && ! $source->hidden();
        } catch (Throwable) {
            $claimed = false;
        }

        if (! $claimed) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::FolderNotClaimed);
        }

        return $path;
    }

    private function publicId(string $path): string
    {
        $path = $this->checkedPath($path);

        return $this->prefix().'/'.$path;
    }

    private function checkedPath(string $path): string
    {
        if (! PrivateFileRules::isPath($path)) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::InvalidPath);
        }

        return $path;
    }

    /**
     * Without a prefix nothing is scoped to this site: a file could land among another site's.
     */
    private function prefix(): string
    {
        $prefix = $this->resolver->prefix();

        if ($prefix === '') {
            throw new PrivateFileRefusedException(PrivateFileRefusal::EmptyPrefix);
        }

        return $prefix;
    }

    /**
     * Cloudinary is outside the rolled back transaction of an impersonation (core#572).
     */
    private function assertNotImpersonating(): void
    {
        if ($this->impersonation->isActive()) {
            throw new PrivateFileRefusedException(PrivateFileRefusal::Impersonating);
        }
    }

    private function unavailable(string $reason, ?Throwable $e = null, ?string $path = null): PrivateFileUnavailableException
    {
        Log::warning('[PrivateFiles] The private file store could not be used.', array_filter([
            'reason' => $reason,
            'path' => $path,
            // Only the class: the message may name the signed address
            'exception' => $e instanceof Throwable ? $e::class : null,
        ], static fn (?string $value): bool => $value !== null));

        return PrivateFileUnavailableException::because($reason.($e instanceof Throwable ? ' ('.$e::class.')' : ''));
    }

    private function client(): Cloudinary
    {
        if ($this->client instanceof Cloudinary) {
            return $this->client;
        }

        try {
            return $this->client = ($this->cloudinary)();
        } catch (Throwable $e) {
            throw $this->unavailable('client could not be built', $e);
        }
    }
}
