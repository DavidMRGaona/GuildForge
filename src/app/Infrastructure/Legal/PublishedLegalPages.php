<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

use App\Application\Services\LegalPageServiceInterface;

/**
 * Which legal pages are published, asked once for everything one page of the site draws: the menus and the
 * configurable footer (core#1397). Bound scoped. A failure is let through and never remembered.
 */
final class PublishedLegalPages
{
    /** @var array<string, string>|null */
    private ?array $titles = null;

    public function __construct(
        private readonly LegalPageServiceInterface $legalPages,
    ) {}

    /**
     * @return array<string, string> Titles by slug
     */
    public function titles(): array
    {
        return $this->titles ??= $this->legalPages->getPublishedTitles();
    }
}
