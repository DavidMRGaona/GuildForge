<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Application\DTOs\Response\AuthorResponseDTO;
use App\Application\Services\SiteBrandingServiceInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Who signs an article, as any visitor sees it: the author's public name and picture, or the site
 * when the author has no public name or the account is deactivated. The account's name and id are no
 * fields of the page, and neither is the picture of somebody the page does not name (core#1164). The
 * path of a picture may still hold the id: profile pictures are stored under it.
 *
 * @property AuthorResponseDTO|null $resource
 */
final class AuthorResource extends JsonResource
{
    /**
     * @return array{displayName: string, avatarPublicId: string|null}
     */
    public function toArray(Request $request): array
    {
        $author = $this->resource;

        if ($author === null || $author->displayName === null) {
            return ['displayName' => app(SiteBrandingServiceInterface::class)->siteName(), 'avatarPublicId' => null];
        }

        return ['displayName' => $author->displayName, 'avatarPublicId' => $author->avatarPublicId];
    }
}
