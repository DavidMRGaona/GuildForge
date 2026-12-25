<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalLabels;

use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Legal\Services\SiteLabelsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalEntityLabel;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Legal\Enums\SiteLabel;
use App\Domain\Legal\Enums\UsageStatisticsLabel;
use App\Filament\Pages\Settings\AnalyticsSettings;
use App\Filament\Pages\Settings\PrivacySettings;
use App\Filament\Pages\Settings\ProposalSettings;
use Filament\Pages\Page;
use Throwable;

/**
 * The labels a legal text may hold and what each would show now (core#1306), for the table under the
 * editors of «Páginas legales», and for the editor of a text of one's own (core#1286). The lists come from
 * the enums that already name the labels, so a label added there and not described in `lang` fails a test.
 *
 * The labels of the retention periods and of the usage statistics are offered for the privacy policy alone, and
 * each label of what the site does (core#1307) only for the page it belongs to (see LegalTextPage).
 */
final readonly class LegalLabelsCatalog
{
    public function __construct(
        private SettingsServiceInterface $settings,
        private RetentionLabelsInterface $retention,
        private SiteLabelsInterface $site,
    ) {}

    /**
     * @return list<LegalLabelGroup>
     */
    public function groups(LegalTextPage $page): array
    {
        $groups = [new LegalLabelGroup(__('filament.pages.legal.labels_table.groups.entity'), $this->entityRows())];

        if ($page === LegalTextPage::PrivacyPolicy) {
            $groups[] = new LegalLabelGroup(__('filament.pages.legal.labels_table.groups.retention'), $this->retentionRows());
            $groups[] = new LegalLabelGroup(__('filament.pages.legal.labels_table.groups.usage'), $this->usageRows());
        }

        if ($page->siteLabels() !== []) {
            $groups[] = new LegalLabelGroup(__('filament.pages.legal.labels_table.groups.site'), $this->siteRows($page->siteLabels()));
        }

        return $groups;
    }

    /**
     * @return list<LegalLabelRow>
     */
    private function entityRows(): array
    {
        $rows = [];

        foreach (LegalEntityLabel::cases() as $label) {
            $value = $this->entityValue($label);

            $rows[] = new LegalLabelRow(
                token: $label->token(),
                description: (string) __('filament.pages.legal.labels_table.entity.'.$label->value),
                value: $value,
                missing: (string) __('filament.pages.legal.labels_table.missing.entity'),
            );
        }

        return $rows;
    }

    private function entityValue(LegalEntityLabel $label): ?string
    {
        try {
            $value = trim((string) $this->settings->get($label->settingKey(), ''));

            // Without a data protection contact the general address answers, as the public page does
            if ($value === '' && $label === LegalEntityLabel::DataProtectionEmail) {
                $value = trim((string) $this->settings->get(LegalEntityLabel::Email->settingKey(), ''));
            }

            return $value === '' ? null : $value;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<LegalLabelRow>
     */
    private function retentionRows(): array
    {
        $rows = [];

        foreach (RetentionLabel::cases() as $label) {
            $value = $this->plain($this->retention->resolve($label->token()));
            $unavailable = (string) __('legal.retention.unavailable.'.$label->value);
            $isUnreadable = $value === '' || $value === $unavailable;
            [$link, $linkLabel] = $this->retentionLink($label);

            $rows[] = new LegalLabelRow(
                token: $label->token(),
                description: (string) __('filament.pages.legal.labels_table.retention.'.$label->value),
                value: $isUnreadable ? null : $value,
                missing: (string) __('filament.pages.legal.labels_table.missing.retention'),
                link: $link,
                linkLabel: $linkLabel,
            );
        }

        return $rows;
    }

    /**
     * @return array{?string, ?string}
     */
    private function retentionLink(RetentionLabel $label): array
    {
        if ($label === RetentionLabel::RejectedProposals) {
            return [$this->url(ProposalSettings::class), (string) __('filament.pages.legal.labels_table.fill_in.proposals')];
        }

        return [$this->url(PrivacySettings::class), (string) __('filament.pages.legal.labels_table.fill_in.privacy')];
    }

    /**
     * @return list<LegalLabelRow>
     */
    private function usageRows(): array
    {
        $rows = [];
        $link = $this->url(AnalyticsSettings::class);

        foreach (UsageStatisticsLabel::cases() as $label) {
            $value = $this->plain($this->retention->resolve($label->token()));

            $rows[] = new LegalLabelRow(
                token: $label->token(),
                description: (string) __('filament.pages.legal.labels_table.usage.'.$label->value),
                value: $value === '' ? null : $value,
                missing: (string) __('filament.pages.legal.labels_table.missing.usage.'.$label->value),
                link: $link,
                linkLabel: (string) __('filament.pages.legal.labels_table.fill_in.analytics'),
            );
        }

        return $rows;
    }

    /**
     * @param  list<SiteLabel>  $labels
     * @return list<LegalLabelRow>
     */
    private function siteRows(array $labels): array
    {
        return array_map(fn (SiteLabel $label): LegalLabelRow => new LegalLabelRow(
            token: $label->token(),
            description: (string) __('filament.pages.legal.labels_table.site.'.$label->value),
            value: $this->siteValue($label),
            missing: (string) __('filament.pages.legal.labels_table.missing.site.'.$label->value),
        ), $labels);
    }

    /**
     * A sentence as it is; of a table, how many rows it has and their names. Null when the page would say
     * that it cannot be read, or nothing at all.
     */
    private function siteValue(SiteLabel $label): ?string
    {
        $html = $this->site->resolve($label->token());

        if (! $label->isBlock()) {
            $value = $this->plain($html);

            return $value === '' || $value === __('cookies.unavailable.'.$label->value) ? null : $value;
        }

        preg_match_all('/<tr><td>(.*?)<\/td>/s', $html, $rows);

        return $rows[1] === [] ? null : trans_choice('filament.pages.legal.labels_table.table_rows', count($rows[1]), [
            'names' => implode(', ', array_map($this->plain(...), $rows[1])),
        ]);
    }

    /**
     * The address of a settings page, only for whoever may open it; a page that cannot be read says nothing.
     *
     * @param  class-string<Page>  $page
     */
    private function url(string $page): ?string
    {
        try {
            return $page::canAccess() ? $page::getUrl() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The text the public page would show, as plain text: the view escapes it again.
     */
    private function plain(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
