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
use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Removes EXIF (GPS included), IPTC and XMP from the images already stored in Cloudinary
 * (core#962), the way every new upload is cleaned. Without --apply it only reports; with it, each
 * file that had something to remove is uploaded again at the same public id (same URLs), cut
 * without encoding it again unless it was stored turned.
 *
 * Each file checked is remembered (by its size and upload time), so a run stopped half-way or
 * limited with --limit goes on where it was left. The output and the log never name a file:
 * only top-level folders and counts.
 */
final class MediaStripMetadataCommand extends Command
{
    /** Formats that can hold metadata to remove; anything else is not even downloaded */
    private const array FORMATS = ['jpg', 'jpeg', 'png', 'webp'];

    /** Seconds to wait before each new attempt at a failed download or upload */
    private const array RETRY_DELAYS = [2, 10];

    /** Bump to check every file again when the rules of what is removed change */
    private const string CHECKED_KEY = 'media:strip-metadata:v1:';

    protected $signature = 'media:strip-metadata
        {--apply : Upload the cleaned files (without it, only report)}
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

    private int $left = 0;

    /** @var array<string, int> Files with metadata by top-level folder */
    private array $folders = [];

    public function handle(
        MediaCatalogInterface $catalog,
        MediaOriginalsInterface $originals,
        MediaFileIdResolverInterface $resolver,
        ImpersonationContextInterface $impersonation,
        ImageMetadataStripper $metadata,
        CacheRepository $cache,
    ): int {
        // The console keeps one instance of the command: every run starts from zero
        $this->checked = $this->skipped = $this->withMetadata = $this->cleaned = 0;
        $this->nothing = $this->failed = $this->left = 0;
        $this->folders = [];

        // Cloudinary is outside the rolled back transaction of an impersonation (core#572)
        if ($impersonation->isActive()) {
            $this->error('Refused: an impersonation is in progress.');

            return self::FAILURE;
        }

        // Without a prefix the listing would not be scoped to this site
        if ($resolver->prefix() === '') {
            $this->error('Refused: the images disk has no prefix, so the files of this site cannot be told apart.');

            return self::FAILURE;
        }

        $limit = $this->limit();
        $pause = $this->positiveInteger('pause') ?? 0;

        if ($limit === false || $pause === false) {
            $this->error('--limit and --pause must be whole numbers (--limit greater than zero).');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $recheck = (bool) $this->option('recheck');

        try {
            $assets = $this->candidates($catalog->all(), $this->folder());
        } catch (MediaCatalogUnavailableException) {
            $this->error('The Cloudinary listing could not be read: nothing was checked.');

            return self::FAILURE;
        }

        $this->line($apply
            ? 'Cleaning the files that have metadata.'
            : 'Report only: nothing is uploaded. Run again with --apply to clean the files.');

        foreach ($assets as $asset) {
            $key = self::CHECKED_KEY.sha1($resolver->prefix().'/'.$asset->id->value);

            if (! $recheck && $cache->get($key) === $this->fingerprint($asset)) {
                $this->skipped++;

                continue;
            }

            if ($limit !== null && $this->checked >= $limit) {
                $this->left++;

                continue;
            }

            $this->checked++;
            $this->process($asset, $key, $apply, $originals, $metadata, $cache);

            if ($pause > 0) {
                Sleep::for($pause)->milliseconds();
            }
        }

        $this->report($apply);

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function process(
        MediaAssetDTO $asset,
        string $key,
        bool $apply,
        MediaOriginalsInterface $originals,
        ImageMetadataStripper $metadata,
        CacheRepository $cache,
    ): void {
        try {
            $contents = $this->withRetries(static fn (): string => $originals->read($asset));
            $cleaned = $metadata->clean($contents);
        } catch (Throwable $e) {
            $this->recordFailure('read', $e);

            return;
        }

        if ($cleaned === $contents) {
            $this->nothing++;
            $cache->forever($key, $this->fingerprint($asset));

            return;
        }

        $this->withMetadata++;
        $folder = strstr($asset->id->value, '/', true);
        $folder = $folder === false ? '(root)' : $folder;
        $this->folders[$folder] = ($this->folders[$folder] ?? 0) + 1;

        // A report never marks a file with metadata as done: --apply must still clean it
        if (! $apply) {
            return;
        }

        try {
            $stored = $this->withRetries(static fn (): ?MediaAssetDTO => $originals->overwrite($asset, $cleaned));
        } catch (Throwable $e) {
            $this->recordFailure('upload', $e);

            return;
        }

        $this->cleaned++;

        // As the store now describes it; when it said nothing, the next run checks it once more
        if ($stored instanceof MediaAssetDTO) {
            $cache->forever($key, $this->fingerprint($stored));
        }
    }

    /**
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
            } catch (MediaCatalogUnavailableException) {
                // Rate limits and passing network failures: wait and try again
                Sleep::for($delay)->seconds();
            }
        }

        return $call();
    }

    /**
     * Never the file or the exception message: only what failed and the exception's class.
     */
    private function recordFailure(string $step, Throwable $e): void
    {
        $this->failed++;
        Log::warning('Image metadata could not be removed from a stored file', [
            'step' => $step,
            'exception' => $e::class,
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
            static fn (MediaAssetDTO $asset): bool => $asset->resourceType === 'image'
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
        $limit = $this->positiveInteger('limit');

        return $limit === 0 ? false : $limit;
    }

    /**
     * @return int|false|null null when not given, false when it is not a whole number of zero or more
     */
    private function positiveInteger(string $option): int|false|null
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
