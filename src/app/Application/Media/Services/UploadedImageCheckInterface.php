<?php

declare(strict_types=1);

namespace App\Application\Media\Services;

use App\Domain\Media\Exceptions\UploadedImageRefusedException;

/**
 * Whether an image would be stored (core#1096), asked by form fields so the person learns it before
 * anything is saved. The check that counts is the one made when storing it.
 */
interface UploadedImageCheckInterface
{
    /**
     * Returns when the image can be stored, or when the file is not an image the site cleans (its type is
     * the business of the field's other rules).
     *
     * @throws UploadedImageRefusedException
     */
    public function check(string $contents): void;
}
