<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\DTOs\Response\LegalPageResponseDTO;

interface LegalPageServiceInterface
{
    /**
     * Get a published legal page by its slug.
     *
     * @return LegalPageResponseDTO|null The page DTO if published, null otherwise
     */
    public function getPublishedPage(string $slug): ?LegalPageResponseDTO;

    /**
     * A legal text as the page shows it: the labels filled in and the HTML cleaned (core#1286). It does not
     * read the page's settings and says nothing of whether the page is published.
     */
    public function render(string $content): string;

    /**
     * Check if a slug corresponds to a known legal page.
     */
    public function isValidSlug(string $slug): bool;

    /**
     * The published legal pages, in their usual order: slug => title.
     *
     * @return array<string, string>
     */
    public function getPublishedTitles(): array;
}
