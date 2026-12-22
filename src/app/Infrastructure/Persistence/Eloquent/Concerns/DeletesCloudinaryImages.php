<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Concerns;

use App\Application\Media\Services\MediaFileReleaserInterface;

/**
 * Lets go of the Cloudinary images of a model when it is deleted for good or an image is replaced or cleared.
 *
 * Always after the write, waiting for the open transaction to commit (with none, it runs at once): a change
 * that is undone keeps its files. So pages that write several records in one save run in a transaction. A soft
 * delete lets go of nothing (core#1087): the record can be restored, and its images with it.
 *
 * A file can be chosen from the media library, so it may be shared with other records: it is released through
 * MediaFileReleaserInterface, which deletes it only if nobody uses it. A model whose files are never shared
 * (profile pictures) overrides letGoOfCloudinaryImage().
 *
 * Models using this trait must define the `$cloudinaryImageFields` property:
 * protected array $cloudinaryImageFields = ['image_public_id'];
 */
trait DeletesCloudinaryImages
{
    protected static function bootDeletesCloudinaryImages(): void
    {
        // After the write, so the sources read the new values
        static::updated(static function (self $model): void {
            $model->letGoOfReplacedCloudinaryImages();
        });

        static::deleted(static function (self $model): void {
            // Without SoftDeletes there is no such method, and every deletion is for good
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            $model->letGoOfCloudinaryImages();
        });
    }

    protected function letGoOfCloudinaryImages(): void
    {
        foreach ($this->getCloudinaryImageFields() as $field) {
            $path = $this->getAttribute($field);

            if (is_string($path) && $path !== '') {
                $this->letGoOfCloudinaryImage($path);
            }
        }
    }

    protected function letGoOfReplacedCloudinaryImages(): void
    {
        foreach ($this->getCloudinaryImageFields() as $field) {
            $old = $this->getOriginal($field);

            if ($this->wasChanged($field) && is_string($old) && $old !== '') {
                $this->letGoOfCloudinaryImage($old);
            }
        }
    }

    /**
     * One image this model no longer uses. It waits for the commit by itself.
     */
    protected function letGoOfCloudinaryImage(string $path): void
    {
        resolve(MediaFileReleaserInterface::class)->release($path);
    }

    /**
     * Get the Cloudinary image fields for this model.
     *
     * @return array<string>
     */
    protected function getCloudinaryImageFields(): array
    {
        return $this->cloudinaryImageFields;
    }
}
