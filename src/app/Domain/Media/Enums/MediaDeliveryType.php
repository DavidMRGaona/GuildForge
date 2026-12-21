<?php

declare(strict_types=1);

namespace App\Domain\Media\Enums;

/**
 * How Cloudinary delivers a stored file (core#1015): `upload` files open for anybody with their address;
 * `private` ones only through an address signed with the site's secret, which the server alone builds.
 */
enum MediaDeliveryType: string
{
    case Upload = 'upload';
    case Private = 'private';

    /** Whether the library may draw, open or copy the address of the file */
    public function isPublic(): bool
    {
        return $this === self::Upload;
    }
}
