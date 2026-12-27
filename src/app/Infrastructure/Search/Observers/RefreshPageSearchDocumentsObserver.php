<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Observers;

use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Search\Services\SearchIndexerInterface;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Privacy\RetentionSettingsStore;
use App\Infrastructure\Proposals\Services\ProposalSettingsService;
use App\Infrastructure\Search\Sources\PageSearchSource;
use App\Infrastructure\Services\LegalPageService;

/**
 * The fixed pages live in settings rows, so a row written or deleted refreshes the documents it feeds.
 *
 * Refreshing is also how a page leaves the index: when it is unpublished the source answers no document.
 */
final class RefreshPageSearchDocumentsObserver
{
    /** Settings that a label of the privacy policy reads when it is shown, besides the retention periods */
    private const array LEGAL_TEXT_KEYS = [
        AnalyticsSettingsServiceInterface::TOOL_NAME_KEY,
        AnalyticsSettingsServiceInterface::TOOL_HOSTED_IN_KEY,
        AnalyticsSettingsServiceInterface::TOOL_PROVIDER_KEY,
        AnalyticsSettingsServiceInterface::TOOL_PROVIDER_OUTSIDE_EEA_KEY,
        AnalyticsSettingsServiceInterface::RETENTION_MONTHS_KEY,
        ProposalSettingsService::REJECTED_RETENTION_DAYS,
    ];

    private const string TYPE = 'pages';

    /** Settings that feed the «Sobre nosotros» document */
    private const array ABOUT_KEYS = ['about_tagline', 'about_history', 'about_activities', 'join_steps'];

    /** @var array<string, true> */
    private array $pending = [];

    private bool $holding = false;

    /**
     * A row saved: the documents it feeds are noted, only when its value really changed. Nothing is queued yet,
     * because the settings cache is renewed after the write and a job that read it earlier would index old text:
     * SettingsService::set() calls queuePending() once the cache is cleared.
     */
    public function changed(SettingModel $setting): void
    {
        if (! $setting->wasRecentlyCreated && ! $setting->wasChanged('value')) {
            return;
        }

        $this->note($setting);
    }

    /**
     * A row deleted: the cache is not involved, so the documents are refreshed at once.
     */
    public function deleted(SettingModel $setting): void
    {
        $this->note($setting);
        $this->queuePending();
    }

    /**
     * Holds the refreshes while several settings are saved together (a settings page): one per document at the end.
     */
    public function hold(): void
    {
        $this->holding = true;
    }

    public function release(): void
    {
        $this->holding = false;
        $this->queuePending();
    }

    /**
     * Queues one refresh per document noted since the last queuing.
     */
    public function queuePending(): void
    {
        if ($this->holding || $this->pending === []) {
            return;
        }

        $ids = array_keys($this->pending);
        $this->pending = [];
        $indexer = resolve(SearchIndexerInterface::class);

        foreach ($ids as $id) {
            $indexer->refresh(self::TYPE, (string) $id);
        }
    }

    private function note(SettingModel $setting): void
    {
        foreach ($this->documentIds((string) $setting->getAttribute('key')) as $id) {
            $this->pending[$id] = true;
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

        // The retention labels may sit in any legal text (core#1061), so a change of period refreshes all of them
        if ($key === RetentionSettingsStore::SETTING_KEY) {
            return array_keys(LegalPageService::LEGAL_PAGES);
        }

        // So may the data of the analytics tool and the period of rejected proposals (core#1306)
        if (in_array($key, self::LEGAL_TEXT_KEYS, true)) {
            return array_keys(LegalPageService::LEGAL_PAGES);
        }

        // The privacy policy shows its own text or the one last applied, as its mode says (core#1286)
        if (in_array($key, PrivacyPolicyKeys::SHOWN, true)) {
            return [PrivacyPolicyKeys::SLUG];
        }

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            if ($key === $page['prefix'].'published' || $key === $page['prefix'].'content') {
                return [$slug];
            }
        }

        return [];
    }
}
