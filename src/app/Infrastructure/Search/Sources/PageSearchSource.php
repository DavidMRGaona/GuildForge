<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Sources;

use App\Application\DTOs\Response\LegalPageResponseDTO;
use App\Application\Search\Contracts\ChecksSearchHits;
use App\Application\Search\Contracts\IndexedSearchSourceInterface;
use App\Application\Search\DTOs\SearchDocumentDTO;
use App\Application\Services\AboutPageServiceInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Infrastructure\Search\Support\PlainText;

/**
 * The site's fixed pages: «Sobre nosotros» and the legal pages that are published.
 *
 * They are edited in the panel settings, not stored as records: a document is read from the same services
 * the public pages use, so what is found is what is shown. Every one is public.
 */
final readonly class PageSearchSource implements ChecksSearchHits, IndexedSearchSourceInterface
{
    public const string ABOUT = 'about';

    public function __construct(
        private AboutPageServiceInterface $about,
        private LegalPageServiceInterface $legal,
    ) {}

    public function type(): string
    {
        return 'pages';
    }

    public function label(): string
    {
        return __('search.sources.pages.label');
    }

    public function itemLabel(): string
    {
        return __('search.sources.pages.item');
    }

    public function pastLabel(): ?string
    {
        return null;
    }

    public function document(string $id): ?SearchDocumentDTO
    {
        if ($id === self::ABOUT) {
            return $this->aboutDocument();
        }

        return $this->legalDocument($id);
    }

    /**
     * @return iterable<SearchDocumentDTO>
     */
    public function documents(): iterable
    {
        yield $this->aboutDocument();

        foreach (array_keys($this->legal->getPublishedTitles()) as $slug) {
            $document = $this->legalDocument($slug);

            if ($document instanceof SearchDocumentDTO) {
                yield $document;
            }
        }
    }

    /**
     * @param  non-empty-list<string>  $ids
     * @return list<string>
     */
    public function visibleSearchHits(array $ids, ?object $user): array
    {
        $visible = [self::ABOUT, ...array_keys($this->legal->getPublishedTitles())];

        return array_values(array_intersect($ids, $visible));
    }

    private function aboutDocument(): SearchDocumentDTO
    {
        $about = $this->about->getAboutPageData();

        $parts = [$about->aboutTagline, $about->aboutHistory];
        foreach ($about->activities as $activity) {
            $parts[] = $activity->title.' '.$activity->description;
        }
        foreach ($about->joinSteps as $step) {
            $parts[] = $step->title.' '.($step->description ?? '');
        }

        return new SearchDocumentDTO(
            id: self::ABOUT,
            title: __('navigation.routes.about'),
            body: PlainText::from(implode(' ', $parts)),
            url: route('about', [], false),
        );
    }

    private function legalDocument(string $slug): ?SearchDocumentDTO
    {
        if (! $this->legal->isValidSlug($slug)) {
            return null;
        }

        $page = $this->legal->getPublishedPage($slug);

        if (! $page instanceof LegalPageResponseDTO) {
            return null;
        }

        return new SearchDocumentDTO(
            id: $slug,
            title: $page->title,
            body: PlainText::from($page->content),
            url: route('legal.show', $slug, false),
        );
    }
}
