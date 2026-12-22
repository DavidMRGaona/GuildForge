<?php

declare(strict_types=1);

namespace App\Console\Commands\Media;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Media\DTOs\MediaAssetDTO;
use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaOriginalsInterface;
use App\Domain\Media\Exceptions\MediaCatalogUnavailableException;
use App\Infrastructure\Images\ImageMetadataStripper;
use App\Infrastructure\Images\UploadedImageCleaner;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Removes EXIF (GPS included), IPTC and XMP from the images already stored in Cloudinary
 * (core#962), the way every new upload is cleaned. Without --apply it only reports and writes
 * nothing down; with it, after a confirmation naming the cloud and the prefix, each file that had
 * something to remove is uploaded again at the same public id (same URLs), cut without encoding it
 * again unless it was stored turned or something in it is not understood (core#1096). A file that cannot be
 * cleaned is counted as failed and left as it is.
 *
 * Nothing is uploaded unless the download is the original (its size is the one the listing gave
 * and it is an image this command cleans), the file still exists unchanged right before the upload
 * and the cleaned image can be read with the expected size. Each file checked with --apply is
 * remembered (by its size and upload time), so a run stopped half-way or limited with --limit goes
 * on where it was left. The output never names a file, the log only by a short hash.
 */
final class MediaStripMetadataCommand extends Command
{
    /** Formats that can hold metadata to remove; anything else is not even downloaded */
    private const array FORMATS = ['jpg', 'jpeg', 'png', 'webp'];

    /** Seconds to wait before each new attempt at a download, lookup or upload that may pass */
    private const array RETRY_DELAYS = [2, 10];

    /** Bump to check every file again when the rules of what is removed change */
    private const string CHECKED_KEY = 'media:strip-metadata:v3:';

    protected $signature = 'media:strip-metadata
        {--apply : Upload the cleaned files (without it, only report)}
        {--force : Do not ask before uploading}
        {--folder= : Only files under this folder (e.g. events or events/2026)}
        {--limit= : Check at most this many files in this run}
        {--pause=250 : Milliseconds to wait between files}
        {--recheck : Check again files already checked by an earlier run}';

    protected $description = 'Remove EXIF (GPS included), IPTC and XMP from the images already stored in Cloudinary';

    private int $checked = 0;

    private int $skipped = 0;

    private int $withMetadata = 0;

    private int $cleaned = 0;

    private int $nothing = 0;

    private int $failed = 0;

    private int $gone = 0;

    private int $left = 0;

    /** @var array<string, int> Files with metadata by top-level folder */
    private array $folders = [];

    public function handle(
        MediaCatalogInterface $catalog,
        MediaOriginalsInterface $originals,
        MediaFileIdResolverInterface $resolver,
        ImpersonationContextInterface $impersonation,
        ImageMetadataStripper $metadata,
        UploadedImageCleaner $cleaner,
        CacheRepository $cache,
    ): int {
        // The console keeps one instance of the command: every run starts from zero
        $this->checked = $this->skipped = $this->withMetadata = $this->cleaned = 0;
        $this->nothing = $this->failed = $this->gone = $this->left = 0;
        $this->folders = [];

        // Cloudinary is outside the rolled back transaction of an impersonation (core#572)
        if ($impersonation->isActive()) {
            $this->error('Refused: an impersonation is in progress.');

            return self::FAILURE;
        }

        // Without a prefix the listing would not be scoped to this site
        $prefix = $resolver->prefix();

        if ($prefix === '') {
            $this->error('Refused: the images disk has no prefix, so the files of this site cannot be told apart.');

            return self::FAILURE;
        }

        $limit = $this->limit();
        $pause = $this->wholeNumber('pause') ?? 0;

        if ($limit === false || $pause === false) {
            $this->error('--limit and --pause must be whole numbers (--limit greater than zero).');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $recheck = (bool) $this->option('recheck');

        if ($apply && ! $this->confirmed($originals, $prefix)) {
            $this->line('Nothing was changed.');

            return self::SUCCESS;
        }

        try {
            $assets = $this->candidates($catalog->all(), $this->folder());
        } catch (MediaCatalogUnavailableException) {
            $this->error('The Cloudinary listing could not be read: nothing was checked.');

            return self::FAILURE;
        }

        $this->line($apply
            ? 'Cleaning the files that have metadata.'
            : 'Report only: nothing is uploaded or written down. Run again with --apply to clean the files.');

        foreach ($assets as $asset) {
            $key = self::CHECKED_KEY.sha1($prefix.'/'.$asset->id->value);

            if (! $recheck && $cache->get($key) === $this->fingerprint($asset)) {
                $this->skipped++;

                continue;
            }

            if ($limit !== null && $this->checked >= $limit) {
                $this->left++;

                continue;
            }

            $this->checked++;
            $this->process($asset, $apply ? $key : null, $catalog, $originals, $metadata, $cleaner, $cache);

            if ($pause > 0) {
                Sleep::for($pause)->milliseconds();
            }
        }

        $this->report($apply);

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  string|null  $key  Where to remember the file once settled; null in a report, which writes nothing down
     */
    private function process(
        MediaAssetDTO $asset,
        ?string $key,
        MediaCatalogInterface $catalog,
        MediaOriginalsInterface $originals,
        ImageMetadataStripper $metadata,
        UploadedImageCleaner $cleaner,
        CacheRepository $cache,
    ): void {
        try {
            $contents = $this->withRetries(static fn (): string => $originals->read($asset));

            // A transformed copy (automatic format, a default transformation) or a page answered
            // in its place would look clean: only the original counts
            if (strlen($contents) !== $asset->bytes || ! $metadata->supports($contents)) {
                throw new RuntimeException('The download is not the stored original');
            }

            $cleaned = $cleaner->clean($contents);
        } catch (Throwable $e) {
            $this->recordFailure($asset, 'read', $e);

            return;
        }

        if ($cleaned === $contents) {
            $this->nothing++;

            if ($key !== null) {
                $cache->forever($key, $this->fingerprint($asset));
            }

            return;
        }

        $this->withMetadata++;
        $folder = strstr($asset->id->value, '/', true);
        $folder = $folder === false ? '(root)' : $folder;
        $this->folders[$folder] = ($this->folders[$folder] ?? 0) + 1;

        if (! $this->sameImage($contents, $cleaned, $metadata->orientation($contents), $asset)) {
            $this->recordFailure($asset, 'check', new RuntimeException('The cleaned image cannot be read with the size of the original'));

            return;
        }

        if ($key === null) {
            return;
        }

        try {
            // Deleted or replaced since the listing: uploading would bring back or undo it
            $current = $this->withRetries(static fn (): ?MediaAssetDTO => $catalog->find($asset->id, $asset->resourceType));

            if (! $current instanceof MediaAssetDTO || $this->fingerprint($current) !== $this->fingerprint($asset)) {
                $this->gone++;

                return;
            }

            $stored = $this->withRetries(static fn (): ?MediaAssetDTO => $originals->overwrite($asset, $cleaned));
        } catch (Throwable $e) {
            $this->recordFailure($asset, 'upload', $e);

            return;
        }

        $this->cleaned++;

        // As the store now describes it; when it said nothing, the next run checks it once more
        if ($stored instanceof MediaAssetDTO) {
            $cache->forever($key, $this->fingerprint($stored));
        }
    }

    /**
     * The cleaned bytes are an image the decoders can size, as large as the original once upright
     * (orientations 5 to 8 swap width and height).
     */
    private function sameImage(string $original, string $cleaned, int $orientation, MediaAssetDTO $asset): bool
    {
        $after = @getimagesizefromstring($cleaned);

        if ($after === false) {
            return false;
        }

        $before = @getimagesizefromstring($original);
        [$width, $height] = $before !== false ? [$before[0], $before[1]] : [$asset->width, $asset->height];

        if ($width === null || $height === null) {
            return true;
        }

        if ($orientation >= 5) {
            [$width, $height] = [$height, $width];
        }

        return $after[0] === $width && $after[1] === $height;
    }

    private function confirmed(MediaOriginalsInterface $originals, string $prefix): bool
    {
        if ((bool) $this->option('force') || ! $this->input->isInteractive()) {
            return true;
        }

        try {
            $cloud = $originals->storeName();
        } catch (MediaCatalogUnavailableException) {
            $cloud = '?';
        }

        return $this->confirm("Overwrite the files with metadata of cloud \"{$cloud}\", prefix \"{$prefix}\"?");
    }

    /**
     * Tries again what may pass (rate limits, network, server errors); a refusal that asking again
     * will not change (a missing file, an empty prefix) fails at once.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function withRetries(Closure $call): mixed
    {
        foreach (self::RETRY_DELAYS as $delay) {
            try {
                return $call();
            } catch (MediaCatalogUnavailableException $e) {
                if ($e->isPermanent()) {
                    throw $e;
                }

                Sleep::for($delay)->seconds();
            }
        }

        return $call();
    }

    /**
     * Never the file name or the exception message: what failed, the exception's class and a
     * short hash of the file id, enough to find it again.
     */
    private function recordFailure(MediaAssetDTO $asset, string $step, Throwable $e): void
    {
        $this->failed++;
        Log::warning('Image metadata could not be removed from a stored file', [
            'step' => $step,
            'exception' => $e::class,
            'file' => substr(sha1($asset->id->value), 0, 12),
        ]);
    }

    private function report(bool $apply): void
    {
        if ($this->folders !== []) {
            ksort($this->folders);
            $this->table(
                ['Folder', 'Files with metadata'],
                array_map(static fn (string $folder, int $count): array => [$folder, (string) $count], array_keys($this->folders), $this->folders),
            );
        }

        $this->line('Checked: '.$this->checked);
        $this->line('Skipped, checked before: '.$this->skipped);
        $this->line('With metadata: '.$this->withMetadata);
        $this->line('Cleaned: '.$this->cleaned.($apply ? '' : ' (report only)'));
        $this->line('Nothing to remove: '.$this->nothing);
        $this->line('Failed: '.$this->failed);

        if ($this->gone > 0) {
            $this->line('Skipped, deleted or replaced meanwhile: '.$this->gone);
        }

        if ($this->left > 0) {
            $this->line('Left for a later run: '.$this->left);
        }

        if ($this->failed > 0) {
            $this->warn('Some files could not be checked or cleaned; they are tried again on the next run.');
        }
    }

    /**
     * Images whose format can hold metadata to remove, under the folder asked for, in a stable
     * order (so --limit always goes on from the same place).
     *
     * @param  list<MediaAssetDTO>  $assets
     * @return list<MediaAssetDTO>
     */
    private function candidates(array $assets, ?string $folder): array
    {
        $candidates = array_values(array_filter(
            $assets,
            // Private files are never rewritten here: they are read only through the private store (core#1015)
            static fn (MediaAssetDTO $asset): bool => $asset->resourceType === 'image'
                && $asset->deliveryType->isPublic()
                && in_array(strtolower((string) $asset->format), self::FORMATS, true)
                && ($folder === null || str_starts_with($asset->id->value, $folder.'/')),
        ));

        usort($candidates, static fn (MediaAssetDTO $a, MediaAssetDTO $b): int => strcmp($a->id->value, $b->id->value));

        return $candidates;
    }

    private function fingerprint(MediaAssetDTO $asset): string
    {
        return $asset->bytes.'|'.$asset->uploadedAt->getTimestamp();
    }

    private function folder(): ?string
    {
        $folder = $this->option('folder');
        $folder = is_string($folder) ? trim($folder, '/ ') : '';

        return $folder === '' ? null : $folder;
    }

    /**
     * @return int|false|null null without a limit, false when it is not a positive whole number
     */
    private function limit(): int|false|null
    {
        $limit = $this->wholeNumber('limit');

        return $limit === 0 ? false : $limit;
    }

    /**
     * @return int|false|null null when not given, false when it is not a whole number of zero or more
     */
    private function wholeNumber(string $option): int|false|null
    {
        $value = $this->option($option);

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value >= 0 ? $value : false;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : false;
    }
}
