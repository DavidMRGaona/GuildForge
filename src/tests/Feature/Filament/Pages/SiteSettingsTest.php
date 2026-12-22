<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\DTOs\ThemeSettingsDTO;
use App\Application\Services\SettingsServiceInterface;
use App\Filament\Pages\SiteSettings;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

final class SiteSettingsTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    public function test_member_cannot_access_site_settings(): void
    {
        $this->actingAs(UserModel::factory()->create());

        $this->get(SiteSettings::getUrl())->assertForbidden();
    }

    public function test_editor_without_settings_permissions_cannot_access_site_settings(): void
    {
        $this->actingAs(UserModel::factory()->editor()->create());

        $this->get(SiteSettings::getUrl())->assertForbidden();
    }

    public function test_admin_can_access_site_settings(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $this->get(SiteSettings::getUrl())->assertOk();
    }

    public function test_user_with_maintenance_permission_can_access_site_settings(): void
    {
        $this->actingAs($this->editorWithPermissions(['settings.maintenance']));

        $this->get(SiteSettings::getUrl())->assertOk();
    }

    public function test_user_with_manage_permission_can_access_site_settings(): void
    {
        $this->actingAs($this->editorWithPermissions(['settings.manage']));

        $this->get(SiteSettings::getUrl())->assertOk();
    }

    public function test_admin_sees_general_and_maintenance_fields(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(SiteSettings::class)
            ->assertFormFieldIsVisible('guild_name')
            ->assertFormFieldIsVisible('maintenance_enabled')
            ->assertFormFieldIsVisible('maintenance_message');
    }

    public function test_user_with_only_maintenance_permission_sees_only_maintenance_fields(): void
    {
        $this->actingAs($this->editorWithPermissions(['settings.maintenance']));

        Livewire::test(SiteSettings::class)
            ->assertFormFieldIsVisible('maintenance_enabled')
            ->assertFormFieldIsVisible('maintenance_message')
            ->assertFormFieldIsHidden('guild_name')
            ->assertFormFieldIsHidden('auth_registration_enabled');
    }

    public function test_user_with_only_manage_permission_does_not_see_maintenance_fields(): void
    {
        $this->actingAs($this->editorWithPermissions(['settings.manage']));

        Livewire::test(SiteSettings::class)
            ->assertFormFieldIsVisible('guild_name')
            ->assertFormFieldIsHidden('maintenance_enabled')
            ->assertFormFieldIsHidden('maintenance_message');
    }

    public function test_admin_can_enable_maintenance_mode_with_a_message(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(SiteSettings::class)
            ->fillForm([
                'maintenance_enabled' => true,
                'maintenance_message' => 'Volvemos en 15 minutos',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = app(SettingsServiceInterface::class);
        $this->assertTrue($settings->isMaintenanceModeEnabled());
        $this->assertSame('Volvemos en 15 minutos', $settings->get('maintenance_message'));
    }

    public function test_saving_with_only_maintenance_permission_keeps_other_settings_and_images(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put('logos/light.png', 'logo');

        $settings = app(SettingsServiceInterface::class);
        $settings->set('guild_name', 'Gremio de prueba');
        $settings->set('site_logo_light', 'logos/light.png');
        $settings->set('auth_registration_enabled', '0');

        $this->actingAs($this->editorWithPermissions(['settings.maintenance']));

        Livewire::test(SiteSettings::class)
            ->fillForm(['maintenance_enabled' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings->clearCache();
        $this->assertTrue($settings->isMaintenanceModeEnabled());
        $this->assertSame('Gremio de prueba', $settings->get('guild_name'));
        $this->assertSame('logos/light.png', $settings->get('site_logo_light'));
        $this->assertSame('0', $settings->get('auth_registration_enabled'));
        Storage::disk('images')->assertExists('logos/light.png');
    }

    public function test_saving_with_only_manage_permission_does_not_change_maintenance_mode(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('maintenance_enabled', '1');
        $settings->set('maintenance_message', 'Mensaje existente');

        $this->actingAs($this->editorWithPermissions(['settings.manage']));

        Livewire::test(SiteSettings::class)
            ->fillForm(['guild_name' => 'Nuevo nombre'])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings->clearCache();
        $this->assertSame('Nuevo nombre', $settings->get('guild_name'));
        $this->assertTrue($settings->isMaintenanceModeEnabled());
        $this->assertSame('Mensaje existente', $settings->get('maintenance_message'));
    }

    public function test_font_selects_offer_exactly_what_the_site_accepts(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(SiteSettings::class)
            ->assertFormFieldExists('theme_font_heading', 'form', static fn (Select $field): bool => array_keys($field->getOptions()) === ThemeSettingsDTO::HEADING_FONTS)
            ->assertFormFieldExists('theme_font_body', 'form', static fn (Select $field): bool => array_keys($field->getOptions()) === ThemeSettingsDTO::BODY_FONTS);
    }

    public function test_playfair_display_is_offered_for_headings_only(): void
    {
        $this->assertArrayHasKey('Playfair Display', SiteSettings::fontOptions(ThemeSettingsDTO::HEADING_FONTS));
        $this->assertArrayNotHasKey('Playfair Display', SiteSettings::fontOptions(ThemeSettingsDTO::BODY_FONTS));
    }

    public function test_the_system_font_option_is_translated(): void
    {
        $this->assertSame('Fuente del sistema', SiteSettings::fontOptions(ThemeSettingsDTO::BODY_FONTS)[ThemeSettingsDTO::SYSTEM_FONT]);
    }

    public function test_button_style_select_offers_exactly_what_the_site_accepts(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(SiteSettings::class)
            ->assertFormFieldExists('theme_button_style', 'form', static fn (Select $field): bool => array_keys($field->getOptions()) === ThemeSettingsDTO::BUTTON_STYLES);
    }

    #[DataProvider('textsThatAreNoColour')]
    public function test_a_base_colour_that_is_no_colour_is_refused(string $field, string $value): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(SiteSettings::class)
            ->set("data.{$field}", $value)
            ->call('save')
            ->assertHasFormErrors([$field])
            ->assertSee(__('validation.hex_colour'));

        $this->assertNotSame($value, app(SettingsServiceInterface::class)->get($field));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textsThatAreNoColour(): iterable
    {
        yield 'a name, primary' => ['theme_primary_base_color', 'teal'];
        yield 'a name, accent' => ['theme_accent_base_color', 'teal'];
        // Laravel's own rule takes these, but no palette can be made from them
        yield 'with transparency' => ['theme_primary_base_color', '#0F766E80'];
        yield 'with a line after it' => ['theme_accent_base_color', "#0F766E\n"];
    }

    public function test_every_way_of_writing_a_colour_is_saved_alike(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(SiteSettings::class)
            ->set('data.theme_primary_base_color', '#0f766e')
            ->set('data.theme_accent_base_color', '#F60')
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = app(SettingsServiceInterface::class);
        $this->assertSame('#0F766E', $settings->get('theme_primary_base_color'));
        $this->assertSame('#FF6600', $settings->get('theme_accent_base_color'));
    }

    public function test_a_colour_stored_without_its_hash_does_not_block_the_rest(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $settings = app(SettingsServiceInterface::class);
        $settings->set('theme_primary_base_color', '0F766E');

        Livewire::test(SiteSettings::class)
            ->set('data.guild_name', 'Una asociación')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Una asociación', $settings->get('guild_name'));
        $this->assertSame('#0F766E', $settings->get('theme_primary_base_color'));
    }

    public function test_an_emptied_colour_previews_the_default_one(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(SiteSettings::class)
            ->set('data.theme_primary_base_color', '')
            ->assertDontSee('Error al generar la paleta');
    }
}
