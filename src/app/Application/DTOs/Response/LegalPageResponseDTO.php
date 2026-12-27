<?php

declare(strict_types=1);

namespace App\Application\DTOs\Response;

use DateTimeImmutable;

final readonly class LegalPageResponseDTO
{
    public function __construct(
        public string $title,
        public string $content,
        public ?DateTimeImmutable $lastUpdated,
        /** The language of the text when it is not the site's to choose: the assembled privacy policy is only in Spanish (core#1286) */
        public ?string $language = null,
    ) {}
}
