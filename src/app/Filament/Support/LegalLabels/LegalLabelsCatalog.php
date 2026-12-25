<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalLabels;

use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalEntityLabel;
use App\Domain\Legal\Enums\RetentionLabel;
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
 * The labels of the retention periods and of the usage statistics only work in the privacy policy: the other
 * pages ask for the groups of the association alone.
 */
final readonly class LegalLabelsCatalog
{
    public function __construct(
        private SettingsServiceInterface $settings,
        private RetentionLabelsInterface $retention,
    ) {}

    /**
     * @return list<LegalLabelGroup>
     */
    public function groups(bool $privacyPolicy): array
    {
        $groups = [new LegalLabelGroup(__('filament.pages.legal.labels_table.groups.entity'), $this->entityRows())];

        if ($privacyPolicy) {
            $groups[] = new LegalLabelGroup(__('filament.pages.legal.labels_table.groups.retention'), $this->retentionRows());
            $groups[] = new LegalLabelGroup(__('filament.pages.legal.labels_table.groups.usage'), $this->usageRows());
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
