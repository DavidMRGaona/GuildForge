<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Jobs;

use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Media\DTOs\MediaAssetDTO;
use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Domain\Media\Enums\MediaDeliveryType;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaFileModel;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaUsageModel;
use App\Infrastructure\Media\Services\MediaIndexWriter;
use App\Infrastructure\Media\Services\MediaSourceSyncState;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings the usage rows of one record in line with its source, then the files they touch: a used file
 * missing from the index is looked up and added, and a file that lost its last usage is removed once the
 * catalog says it no longer exists.
 *
 * A type without an active source keeps its rows (the module may only be disabled in this worker). Any
 * failure is logged and the job ends: with the sync queue it runs at commit time, where an exception would
 * reach the request; the nightly sync settles what was left. Until then, a type whose rows could not be
 * brought in line (the source threw, or cannot be built here) is concealed in the library (core#844).
 */
final class RefreshMediaUsagesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * How a used file missing from the index is looked up, by the resource type of its stored path: the disk
     * stores images, and raw files are those of the private store (core#1015), whose ids have no extension.
     * Only paths the private store gives are looked up as raw: the Admin API is rate limited.
     */
    private const array LOOKUPS = ['image' => MediaDeliveryType::Upload, 'raw' => MediaDeliveryType::Private];

    public int $timeout = 120;

    public function __construct(
        public readonly string $type,
        public readonly string $recordId,
    ) {}

    public function handle(
        MediaSourceRegistryInterface $registry,
        MediaIndexWriter $writer,
        MediaFileIdResolverInterface $resolver,
        MediaSourceSyncState $syncState,
    ): void {
        // Once the rows are written, a failure only touches the files: the type's rows are right
        $written = false;

        try {
            $source = $registry->source($this->type);

            if (! $source instanceof MediaUsageSourceInterface) {
                $syncState->markRefreshFailed($this->type);
                $this->warn('[Media] No active media source for a refreshed record in this process; the type is concealed until the next sync.');

                return;
            }

            $module = $registry->moduleOf($this->type);
            $recordId = MediaIndexWriter::recordId($this->recordId);
            $rows = [];
            /** @var array<string, string> $paths stored path of each used file */
            $paths = [];

            foreach ($source->usagesFor($this->recordId) as $usage) {
                $row = $writer->usageRow($usage, $this->type, $module);

                // A usage of another record would never be replaced by this record's refresh
                if ($row === null || $row['record_id'] !== $recordId) {
                    continue;
                }

                $key = MediaIndexWriter::usageKey($row['file_id'], $row['record_id'], $row['role']);
                // A usage given twice is hidden when any copy is
                $row['is_hidden'] = $row['is_hidden'] || ($rows[$key]['is_hidden'] ?? false);
                $rows[$key] = $row;
                $paths[$row['file_id']] ??= $usage->storedPath;
            }

            $before = DB::transaction(function () use ($recordId, $rows, $writer): array {
                $before = [];
                $stale = [];
                $existing = MediaUsageModel::query()
                    ->where('source_type', $this->type)
                    ->where('record_id', $recordId)
                    ->get(['id', 'file_id', 'record_id', 'role']);

                foreach ($existing as $row) {
                    $before[$row->file_id] = true;

                    if (! isset($rows[MediaIndexWriter::usageKey($row->file_id, $row->record_id, $row->role)])) {
                        $stale[] = $row->id;
                    }
                }

                if ($stale !== []) {
                    MediaUsageModel::query()->whereIn('id', $stale)->delete();
                }

                $writer->upsertUsages($rows);

                return $before;
            });
            $written = true;

            $this->addMissingFiles($paths, $writer, $resolver);
            $this->dropLostFiles(array_keys(array_diff_key($before, $paths)));
        } catch (Throwable $e) {
            if ($written) {
                $this->warn('[Media] The files of a refreshed record could not be updated; the nightly sync will settle them.', $e);

                return;
            }

            $syncState->markRefreshFailed($this->type);
            $this->warn('[Media] The media usages of a record could not be refreshed; the type is concealed until the nightly sync settles them.', $e);
        }
    }

    /**
     * The job never got to finish (a timeout, a worker that died, dependencies that could not be built): its
     * rows may be stale, so the type stays concealed until the next sync (core#844).
     */
    public function failed(?Throwable $e): void
    {
        MediaSourceSyncState::markLost($this->type);
    }

    /**
     * @param  array<string, string>  $paths
     */
    private function addMissingFiles(array $paths, MediaIndexWriter $writer, MediaFileIdResolverInterface $resolver): void
    {
        if ($paths === []) {
            return;
        }

        $known = MediaFileModel::query()->whereIn('file_id', array_map(strval(...), array_keys($paths)))->pluck('file_id')->all();

        foreach (array_diff_key($paths, array_flip($known)) as $fileId => $storedPath) {
            $resourceType = $resolver->resourceType($storedPath);
            $deliveryType = self::LOOKUPS[$resourceType] ?? null;

            if (! $deliveryType instanceof MediaDeliveryType
                || ($deliveryType === MediaDeliveryType::Private && ! PrivateFileRules::isPath((string) $fileId))) {
                continue;
            }

            try {
                $asset = $this->catalog()->find(new MediaFileId((string) $fileId), $resourceType, $deliveryType);
            } catch (Throwable $e) {
                // The catalog is down: the nightly sync adds what is left
                $this->warn('[Media] A used file could not be looked up; it is added by the nightly sync.', $e);

                return;
            }

            if ($asset instanceof MediaAssetDTO) {
                $writer->upsertFiles([$asset], CarbonImmutable::now());
            }
        }
    }

    /**
     * @param  list<array-key>  $fileIds
     */
    private function dropLostFiles(array $fileIds): void
    {
        foreach ($fileIds as $fileId) {
            $fileId = (string) $fileId;

            if (MediaUsageModel::query()->where('file_id', $fileId)->exists()) {
                continue;
            }

            $file = MediaFileModel::query()->where('file_id', $fileId)->first();

            if ($file === null) {
                continue;
            }

            try {
                // A private file asked for as a public one would be «not found» and dropped while it still exists
                $asset = $this->catalog()->find(new MediaFileId($fileId), $file->resource_type, $file->delivery_type);
            } catch (Throwable $e) {
                // Kept: an unused file the catalog cannot vouch for stays listed until the nightly sync
                $this->warn('[Media] A file that lost its last usage could not be looked up; it was kept.', $e);

                return;
            }

            if (! $asset instanceof MediaAssetDTO) {
                // A usage added meanwhile keeps the file
                MediaFileModel::query()->where('file_id', $fileId)->whereDoesntHave('usages')->delete();
            }
        }
    }

    /**
     * Resolved only when a file has to be looked up, inside the callers' try: a catalog that cannot be
     * built is treated as an unavailable one and every file is kept.
     */
    private function catalog(): MediaCatalogInterface
    {
        return resolve(MediaCatalogInterface::class);
    }

    private function warn(string $message, ?Throwable $e = null): void
    {
        Log::warning($message, array_filter([
            'type' => $this->type,
            'record_id' => $this->recordId,
            'exception' => $e,
        ], static fn (mixed $value): bool => $value !== null));
    }
}
