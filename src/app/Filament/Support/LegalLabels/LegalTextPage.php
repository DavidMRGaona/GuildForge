<?php

declare(strict_types=1);

namespace App\Filament\Support\LegalLabels;

use App\Domain\Legal\Enums\SiteLabel;

/**
 * The legal page a text is written for, which decides the labels its table offers besides the data of the
 * association (core#1306, core#1307).
 */
enum LegalTextPage: string
{
    case PrivacyPolicy = 'privacy';
    case LegalNotice = 'notice';
    case CookiePolicy = 'cookies';
    case Terms = 'terms';

    /**
     * The labels of what the site does that belong to this page.
     *
     * @return list<SiteLabel>
     */
    public function siteLabels(): array
    {
        return match ($this) {
            self::CookiePolicy => [SiteLabel::Cookies, SiteLabel::BrowserStorage, SiteLabel::EmbeddedContent, SiteLabel::ChangeCookies],
            self::Terms => [SiteLabel::ReportContent, SiteLabel::DecisionReasons],
            self::PrivacyPolicy, self::LegalNotice => [],
        };
    }

    /**
     * What is said once above the table.
     */
    public function note(): string
    {
        return (string) __('filament.pages.legal.labels_table.'.match ($this) {
            self::PrivacyPolicy => 'retention_note',
            self::LegalNotice => 'entity_only',
            self::CookiePolicy => 'cookies_note',
            self::Terms => 'terms_note',
        });
    }
}
