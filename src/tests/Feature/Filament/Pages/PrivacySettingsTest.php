<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Pages\Settings\PrivacySettings;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\PrivacyRetentionChangeModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Privacy\RetentionSettingsStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

/**
 * «Privacidad» (core#1056): the retention periods of the privacy policy, for the administration
 * alone. Switching one off asks for a box ticked and leaves a warning on the page.
 */
final class PrivacySettingsTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = UserModel::factory()->admin()->create(['name' => 'Laura Ejemplo', 'display_name' => 'Laura']);
    }

    public function test_it_lives_in_the_settings_cluster_with_its_own_slot(): void
    {
        $this->assertSame(SettingsCluster::class, PrivacySettings::getCluster());
        $this->assertSame(80, PrivacySettings::getNavigationSort());
        $this->assertSame('Privacidad', PrivacySettings::getNavigationLabel());
        $this->assertStringEndsWith('/admin/configuracion/privacidad', PrivacySettings::getUrl());
    }

    public function test_only_the_administration_opens_it(): void
    {
        $this->actingAs(UserModel::factory()->editor()->create());
        $this->get(PrivacySettings::getUrl())->assertForbidden();

        // An admin-only permission: no other role can hold it, even when given by hand
        $this->actingAs($this->editorWithPermissions(['privacy.manage', 'settings.manage']));
        $this->get(PrivacySettings::getUrl())->assertForbidden();

        $this->actingAs($this->admin);
        $this->get(PrivacySettings::getUrl())->assertOk()->assertSee('Plazo de gracia de la baja');
    }

    public function test_it_shows_every_period_with_its_default(): void
    {
        $this->page()->assertFormSet([
            'guest_anonymization_enabled' => true,
            'guest_anonymization_amount' => 90,
            'account_inactivity_enabled' => true,
            'account_inactivity_amount' => 2,
            'inactivity_notice_amount' => 30,
            'deletion_grace_amount' => 14,
            'former_members_amount' => 6,
        ]);
    }

    public function test_saving_changes_a_period_and_shows_the_change_in_the_history(): void
    {
        $this->page()
            ->fillForm(['deletion_grace_amount' => 21])
            ->callAction('save')
            ->assertHasNoFormErrors(form: 'form')
            ->assertNotified(__('filament.privacy_settings.saved'));

        $this->assertSame(21, app(RetentionPolicyInterface::class)->deletionGrace()->amount);

        $this->page()
            ->assertSee('Plazo de gracia de la baja')
            ->assertSee('14 días → 21 días')
            ->assertSee('Laura');
    }

    public function test_values_out_of_bounds_are_refused(): void
    {
        $this->page()
            ->fillForm(['deletion_grace_amount' => 31, 'former_members_amount' => 0])
            ->callAction('save')
            ->assertHasFormErrors(['deletion_grace_amount', 'former_members_amount'], 'form');

        $this->assertSame(14, app(RetentionPolicyInterface::class)->deletionGrace()->amount);
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_only_guests_and_inactivity_offer_a_switch(): void
    {
        $page = $this->page()
            ->assertFormFieldExists('guest_anonymization_enabled')
            ->assertFormFieldExists('account_inactivity_enabled');

        foreach (['inactivity_notice', 'deletion_grace', 'former_members'] as $key) {
            $page->assertFormFieldDoesNotExist($key.'_enabled');
        }
    }

    public function test_switching_a_period_off_needs_the_box_and_leaves_a_warning(): void
    {
        $this->page()
            ->fillForm(['guest_anonymization_enabled' => false])
            ->callAction('save', data: ['confirmation' => false])
            ->assertHasActionErrors(['confirmation']);
        $this->assertNotNull(app(RetentionPolicyInterface::class)->guestAnonymization());

        $this->page()
            ->assertDontSee(__('filament.privacy_settings.disabled_warning.heading'))
            ->fillForm(['guest_anonymization_enabled' => false])
            ->callAction('save', data: ['confirmation' => true])
            ->assertHasNoActionErrors();

        $this->assertNull(app(RetentionPolicyInterface::class)->guestAnonymization());
        $this->page()
            ->assertSee(__('filament.privacy_settings.disabled_warning.heading'))
            ->assertSee('Anonimizar a los invitados tras la actividad')
            ->assertSee('90 días → Desactivado');
    }

    public function test_a_save_called_directly_never_switches_a_period_off_unaccepted(): void
    {
        $this->page()
            ->fillForm(['account_inactivity_enabled' => false])
            ->call('save', false)
            ->assertNotified(__('filament.privacy_settings.not_accepted'));

        $this->assertNotNull(app(RetentionPolicyInterface::class)->accountInactivity());
    }

    public function test_saving_checks_the_permission_again(): void
    {
        $page = $this->page()->fillForm(['deletion_grace_amount' => 21]);
        $this->admin->roles()->detach();
        app(AuthorizationServiceInterface::class)->invalidateCacheFor($this->admin);

        // Called straight, with the form already filled: save() checks the permission on its own
        $page->call('save', false)->assertForbidden();

        $this->assertSame(14, app(RetentionPolicyInterface::class)->deletionGrace()->amount);
    }

    public function test_an_unreadable_policy_is_said_and_never_overwritten(): void
    {
        app(SettingsServiceInterface::class)->set(RetentionSettingsStore::SETTING_KEY, 'not json');

        $this->page()
            ->assertSee(__('filament.privacy_settings.unreadable.heading'))
            ->call('save', false)
            ->assertNotified(__('filament.privacy_settings.unreadable.heading'));

        $this->assertSame('not json', app(SettingsServiceInterface::class)->getStored(RetentionSettingsStore::SETTING_KEY));
    }

    public function test_it_is_refused_while_impersonating_in_read_only_mode(): void
    {
        $this->actingAs($this->admin);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $this->admin, ImpersonationMode::ReadOnly, 'log-id');

        Livewire::test(PrivacySettings::class)
            ->fillForm(['deletion_grace_amount' => 21])
            ->callAction('save')
            ->assertNotified(__('filament.impersonation_read_only.refused', ['name' => 'Laura']));

        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    /**
     * @return Testable<PrivacySettings>
     */
    private function page(): Testable
    {
        $this->actingAs($this->admin);

        return Livewire::test(PrivacySettings::class);
    }
}
