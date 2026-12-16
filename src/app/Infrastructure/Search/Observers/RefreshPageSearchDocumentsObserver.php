<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Observers;

use App\Application\Search\Services\SearchIndexerInterface;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Search\Sources\PageSearchSource;
use App\Infrastructure\Services\LegalPageService;

/**
 * The fixed pages live in settings rows, so a row written or deleted refreshes the documents it feeds.
 *
 * Refreshing is also how a page leaves the index: when it is unpublished the source answers no document.
 */
final class RefreshPageSearchDocumentsObserver
{
    private const string TYPE = 'pages';

    /** Settings that feed the «Sobre nosotros» document */
    private const array ABOUT_KEYS = ['about_tagline', 'about_history', 'about_activities', 'join_steps'];

    public function changed(SettingModel $setting): void
    {
        $ids = $this->documentIds((string) $setting->getAttribute('key'));

        if ($ids === []) {
            return;
        }

        $indexer = resolve(SearchIndexerInterface::class);

        foreach ($ids as $id) {
            $indexer->refresh(self::TYPE, $id);
        }
    }

    /**
     * @return list<string>
     */
    private function documentIds(string $key): array
    {
        if (in_array($key, self::ABOUT_KEYS, true)) {
            return [PageSearchSource::ABOUT];
        }

        // The placeholders ({{nombre}}, {{cif}}...) are filled in every legal page
        if (str_starts_with($key, 'legal_entity_')) {
            return array_keys(LegalPageService::LEGAL_PAGES);
        }

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            if ($key === $page['prefix'].'published' || $key === $page['prefix'].'content') {
                return [$slug];
            }
        }

        return [];
    }
}
