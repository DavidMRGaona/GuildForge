<?php

declare(strict_types=1);

namespace App\Infrastructure\Cookies;

use App\Application\Cookies\DTOs\DeclaredBrowserStorageDTO;
use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Domain\Cookies\Enums\BrowserStorageKind;

/**
 * What the core says for the modules that keep something in the browser and do not declare it yet
 * (core#1307), so the cookie policy never leaves it out. What a module declares wins, and then its entry
 * here is deleted.
 *
 * @internal
 */
final class ModuleReserves
{
    /** @var array<string, array<string, array{purpose: string, kind: BrowserStorageKind}>> */
    private const array STORAGE = [
        'announcements' => [
            'guildforge_dismissed_announcements' => ['purpose' => 'dismissed_announcements', 'kind' => BrowserStorageKind::Local],
            'guildforge_popup_views' => ['purpose' => 'popup_views', 'kind' => BrowserStorageKind::Local],
            'guildforge_shown_popups' => ['purpose' => 'shown_popups', 'kind' => BrowserStorageKind::Session],
            'guildforge_popup_page_views' => ['purpose' => 'popup_page_views', 'kind' => BrowserStorageKind::Session],
            'guildforge_viewed_announcements' => ['purpose' => 'viewed_announcements', 'kind' => BrowserStorageKind::Session],
        ],
        'cookie-consent' => [
            'guildforge_cookie_consent' => ['purpose' => 'cookie_choice', 'kind' => BrowserStorageKind::Local],
            'guildforge_visitor_id' => ['purpose' => 'visitor_id', 'kind' => BrowserStorageKind::Local],
            'cookie-consent.banner-shown' => ['purpose' => 'banner_shown', 'kind' => BrowserStorageKind::Session],
        ],
        'forum' => [
            'guildforge:forum:draft:*' => ['purpose' => 'forum_draft', 'kind' => BrowserStorageKind::Local],
            'forum-split-*' => ['purpose' => 'forum_split', 'kind' => BrowserStorageKind::Session],
        ],
        'surveys' => [
            'surveys.draft.*' => ['purpose' => 'survey_draft', 'kind' => BrowserStorageKind::Session],
        ],
    ];

    /**
     * @return list<DeclaredBrowserStorageDTO>
     */
    public static function storageOf(string $module): array
    {
        $storage = [];

        foreach (self::STORAGE[$module] ?? [] as $name => $item) {
            $storage[] = new DeclaredBrowserStorageDTO($name, (string) __('cookies.storage.'.$item['purpose']), $item['kind']);
        }

        return $storage;
    }

    /**
     * @return list<DeclaredCookieDTO>
     */
    public static function cookiesOf(string $module, string $provider): array
    {
        if ($module !== 'cookie-consent') {
            return [];
        }

        return [new DeclaredCookieDTO(
            name: 'guildforge_cookie_consent',
            categorySlug: CoreCookies::CATEGORY,
            provider: $provider,
            purpose: (string) __('cookies.storage.cookie_choice'),
            duration: (string) __('cookies.duration.one_year'),
        )];
    }
}
