<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\DTOs\Response\LegalPageResponseDTO;
use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use Inertia\Inertia;
use Inertia\Response;

final class LegalPageController extends Controller
{
    public function __construct(
        private readonly LegalPageServiceInterface $legalPageService,
        private readonly SeoMetadataFactoryInterface $seo,
    ) {}

    public function show(string $slug): Response
    {
        $page = $this->legalPageService->getPublishedPage($slug);

        if (! $page instanceof LegalPageResponseDTO) {
            abort(404);
        }

        return Inertia::render('Legal/Show', [
            'title' => $page->title,
            'content' => $page->content,
            'language' => $page->language,
            'lastUpdated' => app(TimezoneServiceInterface::class)->iso($page->lastUpdated),
            'seo' => $this->seo->forPage(new SeoPageDTO(title: $page->title))->toArray(),
        ]);
    }
}
