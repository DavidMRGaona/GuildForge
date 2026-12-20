<?php

declare(strict_types=1);

namespace Tests\Integration\Filament\Media\Sources;

use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Filament\Media\Sources\SiteSettingsMediaSource;
use App\Filament\Pages\Settings\AboutPageSettings;
use App\Filament\Pages\SiteSettings;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

final class SiteSettingsMediaSourceTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private function source(): SiteSettingsMediaSource
    {
        return app(SiteSettingsMediaSource::class);
    }

    private function set(string $key, string $value): void
    {
        app(SettingsServiceInterface::class)->set($key, $value);
    }

    public function test_blank_settings_are_not_usages(): void
    {
        $this->set('site_logo_light', '');
        $this->set('site_logo_dark', '   ');

        $this->assertSame([], iterator_to_array($this->source()->usages(), false));
    }

    public function test_usages_list_each_image_setting_with_its_key_and_role(): void
    {
        $this->set('site_logo_light', 'branding/logo.png');
        $this->set('about_hero_image', 'about/hero.jpg');

        $usages = iterator_to_array($this->source()->usages(), false);

        $this->assertCount(2, $usages);
        $this->assertSame('site_logo_light', $usages[0]->recordId);
        $this->assertSame('Logo claro', $usages[0]->role);
        $this->assertSame('about_hero_image', $usages[1]->recordId);
        $this->assertSame('Imagen de Nosotros', $usages[1]->role);
    }

    public function test_each_usage_is_titled_by_its_field_so_copies_of_one_logo_can_be_told_apart(): void
    {
        $this->set('site_logo_light', 'branding/logo-light.svg');
        $this->set('site_favicon_dark', 'branding/favicon-dark.svg');

        $titles = array_map(
            fn ($usage): string => $usage->title,
            iterator_to_array($this->source()->usages(), false),
        );

        $this->assertSame(['Logo claro', 'Favicon oscuro'], $titles);
    }

    public function test_usages_for_one_key_and_unknown_key(): void
    {
        $this->set('site_favicon_dark', 'branding/f.png');

        $this->assertCount(1, $this->source()->usagesFor('site_favicon_dark'));
        $this->assertSame([], $this->source()->usagesFor('site_favicon_light'));
        $this->assertSame([], $this->source()->usagesFor('guild_name'));
    }

    public function test_uses_file_matches_only_the_exact_id(): void
    {
        $this->set('site_logo_email', 'branding/mail.png');

        $this->assertTrue($this->source()->usesFile(new MediaFileId('branding/mail')));
        $this->assertFalse($this->source()->usesFile(new MediaFileId('branding/mail2')));
        $this->assertFalse($this->source()->usesFile(new MediaFileId('branding/MAIL')));
    }

    public function test_edit_url_follows_the_permission_of_each_page(): void
    {
        $settings = $this->editorWithPermissions(['settings.manage']);
        $pages = $this->editorWithPermissions(['pages.manage']);
        $nobody = $this->editorWithPermissions([]);
        $source = $this->source();

        $this->assertSame(SiteSettings::getUrl(), $source->editUrl('site_logo_light', $settings));
        $this->assertNull($source->editUrl('site_logo_light', $pages));
        $this->assertSame(AboutPageSettings::getUrl(), $source->editUrl('about_hero_image', $pages));
        $this->assertNull($source->editUrl('about_hero_image', $settings));
        $this->assertNull($source->editUrl('site_logo_light', $nobody));
        $this->assertNull($source->editUrl('unknown', $settings));
    }

    public function test_each_folder_goes_to_the_source_that_reads_it(): void
    {
        $registry = app(MediaSourceRegistryInterface::class);

        // The editor folder of a core text belongs to the source that reads the text (core#838)
        $this->assertSame('rich_text', $registry->claimingSource(new MediaFileId('events/content/2026/11/x'))?->type());
        $this->assertSame('core.article-text-images', $registry->claimingSource(new MediaFileId('articles/content/2026/11/x'))?->type());
        $this->assertSame('articles', $registry->claimingSource(new MediaFileId('articles/2026/11/x'))?->type());
        $this->assertSame('settings', $registry->claimingSource(new MediaFileId('branding/x'))?->type());
        $this->assertSame('avatars', $registry->claimingSource(new MediaFileId('users/x'))?->type());
        // «Nosotros» keeps its editor images with the settings
        $this->assertSame('settings', $registry->claimingSource(new MediaFileId('about/content/2026/11/x'))?->type());
        // The footer source claims the footer's folders, editor images included (core#698)
        $this->assertSame('footer', $registry->claimingSource(new MediaFileId('footer/content/2026/11/x'))?->type());
        // The banners of public profiles (core#743)
        $this->assertSame('core.profile-banner', $registry->claimingSource(new MediaFileId('profiles/banners/2026/11/x'))?->type());
        // The web proposal forms' folders (core#841); the panel's dated folders stay with their type
        $this->assertSame('core.proposal-images', $registry->claimingSource(new MediaFileId('events/proposals/2026/11/x'))?->type());
        $this->assertSame('core.proposal-images', $registry->claimingSource(new MediaFileId('articles/proposals/2026/11/x'))?->type());
        $this->assertSame('events', $registry->claimingSource(new MediaFileId('events/2026/11/x'))?->type());
        // The avatars of bots (core#875)
        $this->assertSame('core.bot-avatar', $registry->claimingSource(new MediaFileId('bots/2026/11/x'))?->type());
        // The blocks of the editable mails (core#1005)
        $this->assertSame('mail', $registry->claimingSource(new MediaFileId('mail/content/2026/11/x'))?->type());
        $this->assertCount(13, $registry->sources());
    }
}
