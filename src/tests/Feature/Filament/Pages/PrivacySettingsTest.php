<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Authorization\Services\MembersRegisterMemoryInterface;
use App\Application\Mail\Services\MailPauseServiceInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Privacy\Services\RetentionPolicySettingsInterface;
use App\Application\Search\Services\SearchIndexerInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Mail\Enums\MailPauseDuration;
use App\Domain\PersonalData\Exports\DataExportStatus;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\ValueObjects\RetentionSetting;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Pages\Settings\PrivacySettings;
use App\Infrastructure\Authorization\Services\MembersRegisterMemory;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataExportModel;
use App\Infrastructure\Persistence\Eloquent\Models\PrivacyRetentionChangeModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Privacy\RetentionSettingsStore;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Authorization\FakesAssociationMemberHistoryProvider;
use Tests\TestCase;

/**
 * «Privacidad» (core#1056): the retention periods of the privacy policy, for the administration
 * alone. Switching one off asks for a box ticked and leaves a warning on the page.
 */
final class PrivacySettingsTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use FakesAssociationMemberHistoryProvider;
    use LazilyRefreshDatabase;

    private const string ALSO_DECIDED = 'El mismo plazo vale para otros datos de antiguos socios que guarde la web, como los nombres de antiguos cargos cuya cuenta se borró.';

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
            'former_members_enabled' => true,
            'former_members_amount' => 6,
            'email_log_amount' => 90,
            'cookie_consent_log_amount' => 3,
            'archived_contacts_amount' => 2,
            'data_requests_amount' => 3,
            'internal_logs_enabled' => true,
            'internal_logs_amount' => 3,
            'accounting_records_enabled' => true,
            'accounting_records_amount' => 10,
        ]);
    }

    public function test_it_tells_which_sources_keep_people_from_their_copy_and_never_whose(): void
    {
        $this->page()->assertDontSee('Descargar mis datos');

        $person = UserModel::factory()->create(['name' => 'Bruno Ejemplo', 'email' => 'bruno@example.com']);
        foreach ([['game-tables.participants'], ['forum.posts', 'game-tables.participants']] as $sources) {
            PersonalDataExportModel::query()->create(['user_id' => $person->id, 'status' => DataExportStatus::Failed, 'requested_at' => now(), 'failed_sources' => $sources]);
        }

        $this->page()
            ->assertSee('Hay copias de "Descargar mis datos" que no se han podido preparar')
            ->assertSee('forum.posts, game-tables.participants')
            ->assertDontSee('Bruno')
            ->assertDontSee('bruno@example.com');
    }

    public function test_it_says_how_many_deactivated_accounts_wait_for_a_notice_that_does_not_arrive(): void
    {
        $person = UserModel::factory()->create(['name' => 'Bruno Ejemplo']);
        $person->delete();
        $heading = 'Hay cuentas desactivadas de las que la administración no ha recibido el aviso';
        $this->page()->assertDontSee($heading);

        UserModel::query()->withTrashed()->whereKey($person->id)->toBase()->update(['deleted_at' => now()->subYears(3)]);

        $this->page()->assertSee($heading)->assertSee('Es 1 cuenta')->assertSee('todavía no ha pasado la revisión diaria')->assertSee('a los 7 días si rebota')->assertDontSee('Bruno');

        // With the mails paused, that is why, and what to do about it
        app(MailPauseServiceInterface::class)->pause($this->admin, MailPauseDuration::Indefinite);
        $this->page()
            ->assertSee($heading)
            ->assertSee('la administración tiene los correos en pausa')
            ->assertSee('quita la pausa')
            ->assertDontSee('a los 7 días si rebota')
            ->assertDontSee($this->admin->name);
    }

    public function test_it_says_that_the_members_register_is_not_there_only_when_it_matters(): void
    {
        $heading = 'El registro de socios no está disponible';
        $this->page()->assertDontSee($heading)->assertActionDoesNotExist($this->retire());

        $this->rememberedRegister();
        $this->page()
            ->assertSee($heading)
            ->assertSee('ninguna cuenta se da de baja por falta de uso')
            ->assertActionVisible($this->retire());

        // Offered again, or with nobody leaving for lack of use anyway
        $this->fakeAssociationMemberHistoryProvider();
        $this->page()->assertDontSee($heading);
        $this->withoutAssociationMemberHistoryProvider();
        $this->otherAdminSaves(['account_inactivity' => new RetentionSetting(2, false)], riskAccepted: true);
        $this->page()->assertDontSee($heading);
    }

    public function test_saying_that_there_is_no_register_any_more_needs_the_box(): void
    {
        $this->rememberedRegister();

        $page = $this->page()
            ->fillForm(['deletion_grace_amount' => 21])
            ->mountAction($this->retire())
            ->assertMountedActionModalSee('Quien sea socio y no lo tenga será una cuenta más')
            ->callMountedAction()
            ->assertHasFormErrors(['confirmation']);
        $this->assertTrue($this->app->make(MembersRegisterMemoryInterface::class)->isMissing());

        $page->fillForm(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified(Notification::make()
                ->title('Guardado: los socios se reconocen solo por su rol')
                ->body('La próxima revisión diaria volverá a mirar las cuentas sin uso.')
                ->success())
            ->assertDontSee('El registro de socios no está disponible')
            // What was being typed stays, not saved
            ->assertSet('data.deletion_grace_amount', 21);
        $this->assertFalse($this->app->make(MembersRegisterMemoryInterface::class)->isMissing());
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_a_register_that_came_back_meanwhile_is_not_forgotten(): void
    {
        $this->rememberedRegister();
        $page = $this->page()->mountAction($this->retire())->fillForm(['confirmation' => true]);
        $this->fakeAssociationMemberHistoryProvider();

        $page->callMountedAction()
            ->assertNotified('No se ha cambiado nada: el registro de socios vuelve a estar disponible.')
            ->assertDontSee('El registro de socios no está disponible');

        $this->withoutAssociationMemberHistoryProvider();
        $this->assertTrue($this->app->make(MembersRegisterMemoryInterface::class)->isMissing());
    }

    public function test_the_second_of_two_people_who_confirm_is_told_the_same(): void
    {
        $this->rememberedRegister();
        $page = $this->page()->mountAction($this->retire())->fillForm(['confirmation' => true]);
        $this->assertTrue($this->app->make(MembersRegisterMemoryInterface::class)->retire((string) $this->admin->id));

        $page->callMountedAction()->assertNotified('Guardado: los socios se reconocen solo por su rol');
    }

    public function test_only_looking_as_somebody_else_does_not_say_there_is_no_register(): void
    {
        $this->rememberedRegister();
        $this->actingAs($this->admin);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $this->admin, ImpersonationMode::ReadOnly, 'log-id');

        Livewire::test(PrivacySettings::class)
            ->callAction($this->retire(), ['confirmation' => true])
            ->assertNotified(__('filament.impersonation_read_only.refused', ['name' => 'Laura']));

        $this->assertTrue($this->app->make(MembersRegisterMemoryInterface::class)->isMissing());
    }

    public function test_saying_there_is_no_register_checks_the_permission_again(): void
    {
        $this->rememberedRegister();
        $page = $this->page()->mountAction($this->retire())->fillForm(['confirmation' => true]);

        $this->actingAs(UserModel::factory()->editor()->create());
        $page->callMountedAction()->assertForbidden();

        $this->assertTrue($this->app->make(MembersRegisterMemoryInterface::class)->isMissing());
    }

    private function rememberedRegister(): void
    {
        SettingModel::query()->create(['key' => MembersRegisterMemory::SEEN_AT, 'value' => '2026-12-28T08:30:00Z']);
    }

    private function retire(): TestAction
    {
        return TestAction::make('retireMembersRegister')->schemaComponent(PrivacySettings::MEMBERS_REGISTER_KEY, schema: 'form');
    }

    public function test_a_copy_that_failed_with_no_source_to_blame_points_to_the_server(): void
    {
        PersonalDataExportModel::query()->create(['user_id' => UserModel::factory()->create()->id, 'status' => DataExportStatus::Failed, 'requested_at' => now(), 'failed_sources' => []]);

        $this->page()->assertSee('No ha fallado ninguna fuente de datos');
    }

    /** core#1093: a source that is right may hold too much of one person, and nobody else is kept from theirs */
    public function test_a_copy_that_died_says_where_it_stopped_apart_from_what_fails(): void
    {
        $failed = static fn (array $attributes) => PersonalDataExportModel::query()->create(['user_id' => UserModel::factory()->create()->id, 'status' => DataExportStatus::Failed, 'requested_at' => now(), 'failed_sources' => [], ...$attributes]);
        $failed(['reading_source' => 'core.private-messages', 'requested_at' => '2026-12-20 10:00:00']);
        // Neither a stop nor a failing source: its day is not the one to tell
        $failed(['requested_at' => '2026-12-26 10:00:00']);

        $this->page()
            ->assertSee('Alguna copia se paró mientras leía estos datos: Mensajes privados. La última se pidió el 20/12/2026')
            ->assertDontSee('26/12/2026')
            ->assertDontSee('Fallan estas fuentes')
            ->assertDontSee('No ha fallado ninguna fuente');

        // A module that is gone has no name any more
        $failed(['failed_sources' => ['core.email-log', 'old-board.posts'], 'requested_at' => '2026-12-22 10:00:00']);

        $this->page()
            ->assertSee('La última se pidió el 22/12/2026')
            ->assertSee('Fallan estas fuentes de datos personales: Correos enviados, old-board.posts.')
            ->assertSee('Además, alguna copia se paró mientras leía estos datos: Mensajes privados.');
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

    public function test_the_cookie_log_says_when_its_period_starts(): void
    {
        $this->page()->assertSee('Se cuenta desde que caduca la elección');
    }

    public function test_shortening_the_cookie_log_needs_the_box(): void
    {
        $this->page()
            ->fillForm(['cookie_consent_log_amount' => 1])
            ->mountAction('save')
            ->assertMountedActionModalSee('"Registro de cookies", de 3 años a 1 año')
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);

        $this->assertSame(3, app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::CookieConsentLog)?->amount);
    }

    /** The module that keeps them may not be installed (core#1194) */
    public function test_the_contacts_of_archived_organizations_say_whom_they_are_and_when_it_applies(): void
    {
        $this->page()
            ->assertSee('Personas de contacto de organizaciones archivadas')
            ->assertSee('Solo se aplica si el sitio lleva un registro de contactos.');
    }

    public function test_the_internal_logs_can_be_switched_off_and_back_on_only_with_the_box(): void
    {
        $key = RetentionPeriodKey::InternalLogs;
        $page = $this->page()
            ->assertSee('salvo la que explica un rol que la persona sigue teniendo')
            ->fillForm(['internal_logs_enabled' => false])
            ->mountAction('save')
            ->assertMountedActionModalSee('Registros internos de la administración')
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertNotNull(app(RetentionPolicyInterface::class)->period($key));

        $page->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSee(__('filament.privacy_settings.disabled_warning.heading'));
        $this->assertNull(app(RetentionPolicyInterface::class)->period($key));

        // As the browser does it: right after an action, fillForm() still points at its dialog
        $page->set('data.internal_logs_enabled', true)
            ->mountAction('save')
            ->assertMountedActionModalSee(__('filament.privacy_settings.risk.reactivate.heading'))
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertNull(app(RetentionPolicyInterface::class)->period($key));
    }

    public function test_shortening_the_accounting_records_needs_the_box_and_never_below_six_years(): void
    {
        $key = RetentionPeriodKey::AccountingRecords;
        $this->page()
            ->assertSee('Proveedores y justificantes de la contabilidad')
            ->assertSee('Solo se aplica si el sitio lleva la tesorería.')
            ->fillForm(['accounting_records_amount' => 5])
            ->callAction('save')
            ->assertHasFormErrors(['accounting_records_amount'], 'form');

        $this->page()
            ->fillForm(['accounting_records_amount' => 6])
            ->mountAction('save')
            ->assertMountedActionModalSee('"Proveedores y justificantes de la contabilidad", de 10 años a 6 años')
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);

        $this->assertSame(10, app(RetentionPolicyInterface::class)->period($key)?->amount);
    }

    public function test_the_accounting_records_can_be_switched_off_and_back_on_only_with_the_box(): void
    {
        $key = RetentionPeriodKey::AccountingRecords;
        $page = $this->page()
            ->fillForm(['accounting_records_enabled' => false])
            ->mountAction('save')
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertNotNull(app(RetentionPolicyInterface::class)->period($key));

        $page->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertNull(app(RetentionPolicyInterface::class)->period($key));

        // As the browser does it: right after an action, fillForm() still points at its dialog
        $page->set('data.accounting_records_enabled', true)
            ->mountAction('save')
            ->assertMountedActionModalSee(__('filament.privacy_settings.risk.reactivate.heading'))
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertNull(app(RetentionPolicyInterface::class)->period($key));
    }

    public function test_shortening_the_archived_contacts_needs_the_box(): void
    {
        $this->page()
            ->fillForm(['archived_contacts_amount' => 1])
            ->mountAction('save')
            ->assertMountedActionModalSee('"Personas de contacto de organizaciones archivadas", de 2 años a 1 año')
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);

        $this->assertSame(2, app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::ArchivedContacts)?->amount);
    }

    public function test_only_the_periods_that_may_be_off_offer_a_switch(): void
    {
        $page = $this->page()
            ->assertFormFieldExists('guest_anonymization_enabled')
            ->assertFormFieldExists('account_inactivity_enabled')
            ->assertFormFieldExists('former_members_enabled')
            ->assertFormFieldExists('internal_logs_enabled')
            ->assertFormFieldExists('accounting_records_enabled');

        foreach (['inactivity_notice', 'deletion_grace', 'email_log', 'cookie_consent_log', 'archived_contacts', 'data_requests'] as $key) {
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

    /** core#1236 */
    public function test_keeping_former_members_for_ever_says_what_it_means_and_needs_the_box(): void
    {
        $this->page()
            ->fillForm(['former_members_enabled' => false])
            ->mountAction('save')
            ->assertMountedActionModalSee([
                'Vas a desactivar: "Conservación de exsocios"',
                'sin fecha de fin',
                'más tiempo del necesario',
                'poder justificar',
                'pide que se borren los suyos',
                'módulo de socios',
                'quien tenga ficha de socio',
            ])
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertNotNull(app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::FormerMembers));

        $this->page()
            ->fillForm(['former_members_enabled' => false])
            ->callAction('save', data: ['confirmation' => true])
            ->assertHasNoActionErrors()
            ->assertNotified(__('filament.privacy_settings.saved'));

        $this->assertNull(app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::FormerMembers));
        $this->page()
            ->assertSee(__('filament.privacy_settings.disabled_warning.heading'))
            ->assertSee('Desactivados: "Conservación de exsocios"')
            ->assertSee('6 años → Desactivado')
            ->assertSee('Laura');
    }

    public function test_only_former_members_bring_their_own_warning(): void
    {
        $this->page()
            ->fillForm(['guest_anonymization_enabled' => false])
            ->mountAction('save')
            ->assertMountedActionModalSee('Vas a desactivar')
            ->assertMountedActionModalDontSee('módulo de socios');

        // Shortened while on: the usual dialog already says that it may be tonight, and the box only
        // what else goes with the period
        $this->page()
            ->fillForm(['former_members_amount' => 4])
            ->mountAction('save')
            ->assertMountedActionModalSee(['de 6 años a 4 años', __('filament.privacy_settings.risk.former_members.shorter.heading')])
            ->assertMountedActionModalDontSee(__('filament.privacy_settings.risk.former_members.back_on.heading'));

        $this->page()
            ->fillForm(['email_log_amount' => 31])
            ->mountAction('save')
            ->assertMountedActionModalDontSee(__('filament.privacy_settings.risk.former_members.shorter.heading'));
    }

    /**
     * The period also decides over names kept elsewhere, such as those of the board (core#1340)
     *
     * @param  array<string, bool|int>  $change
     */
    #[TestWith([true, ['former_members_enabled' => false]])]
    #[TestWith([true, ['former_members_amount' => 4]])]
    #[TestWith([false, ['former_members_enabled' => true]])]
    public function test_every_dialog_about_former_members_says_what_else_the_period_decides(bool $isOn, array $change): void
    {
        if (! $isOn) {
            $this->otherAdminSaves(['former_members' => new RetentionSetting(6, false)], riskAccepted: true);
        }

        $this->page()->fillForm($change)->mountAction('save')->assertMountedActionModalSee(self::ALSO_DECIDED);
    }

    public function test_the_period_of_former_members_says_what_else_it_decides(): void
    {
        $this->assertStringContainsString(self::ALSO_DECIDED, __('filament.privacy_settings.periods.former_members.description'));
    }

    public function test_switching_former_members_back_on_says_that_records_are_emptied_that_night(): void
    {
        $this->otherAdminSaves(['former_members' => new RetentionSetting(6, false)], riskAccepted: true);

        $this->page()
            ->fillForm(['former_members_enabled' => true, 'former_members_amount' => 8])
            ->mountAction('save')
            ->assertMountedActionModalSee(['de guardarse sin plazo a 8 años', 'Esta misma noche', 'hace más de 8 años', 'la fecha de nacimiento', 'las notas'])
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertNull(app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::FormerMembers));

        $this->page()
            ->fillForm(['former_members_enabled' => true, 'former_members_amount' => 8])
            ->callAction('save', data: ['confirmation' => true])
            ->assertHasNoActionErrors();
        $this->assertSame(8, app(RetentionPolicyInterface::class)->formerMembers()->amount);
    }

    public function test_shortening_a_period_needs_the_box_and_says_what_is_lost(): void
    {
        $page = $this->page()->fillForm(['email_log_amount' => 31])->mountAction('save');
        $page->assertActionMounted('save')
            ->assertMountedActionModalSee('"Registro de correos enviados", de 90 días a 31 días')
            ->assertMountedActionModalSee(['no se podrá recuperar', 'Acortar un plazo de conservación', 'Acortar y guardar'])
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertSame(90, app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::EmailLog)?->amount);

        $this->page()
            ->fillForm(['email_log_amount' => 31])
            ->callAction('save', data: ['confirmation' => true])
            ->assertHasNoActionErrors()
            ->assertNotified(__('filament.privacy_settings.saved'));
        $this->assertSame(31, app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::EmailLog)->amount);
    }

    public function test_one_dialog_covers_shortening_and_switching_off_at_once(): void
    {
        $this->page()
            ->fillForm(['guest_anonymization_enabled' => false, 'former_members_amount' => 4])
            ->mountAction('save')
            ->assertMountedActionModalSee('Vas a desactivar: "Anonimizar a los invitados tras la actividad"')
            ->assertMountedActionModalSee('"Conservación de exsocios", de 6 años a 4 años')
            ->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertNull(app(RetentionPolicyInterface::class)->guestAnonymization());
        $this->assertSame(4, app(RetentionPolicyInterface::class)->formerMembers()->amount);
    }

    public function test_switching_a_period_back_on_needs_the_box_too(): void
    {
        $this->otherAdminSaves(['guest_anonymization' => new RetentionSetting(90, false)], riskAccepted: true);

        $this->page()
            ->fillForm(['guest_anonymization_enabled' => true])
            ->mountAction('save')
            ->assertMountedActionModalSee('de guardarse sin plazo a 90 días')
            // Nobody is shortening anything (core#1247)
            ->assertMountedActionModalSee(['Volver a activar un plazo de conservación', 'Volver a activar y guardar'])
            ->assertMountedActionModalDontSee(['Acortar', 'acortar']);

        $this->assertNull(app(RetentionPolicyInterface::class)->guestAnonymization());
    }

    /** core#1247 */
    public function test_the_title_covers_shortening_and_switching_back_on_at_once(): void
    {
        $this->otherAdminSaves(['guest_anonymization' => new RetentionSetting(90, false)], riskAccepted: true);

        $this->page()
            ->fillForm(['guest_anonymization_enabled' => true, 'email_log_amount' => 31])
            ->mountAction('save')
            ->assertMountedActionModalSee([
                'Cambiar los plazos de conservación',
                'de guardarse sin plazo a 90 días',
                'de 90 días a 31 días',
                // Nothing is kept without a limit here, so it is not what gets accepted
                __('filament.privacy_settings.risk.shorten.confirmation'),
                'Cambiar y guardar',
            ])
            ->assertMountedActionModalDontSee(['Volver a activar un plazo', 'Acortar']);
    }

    public function test_lengthening_and_what_erases_nothing_kept_save_at_once(): void
    {
        $this->page()
            ->fillForm(['email_log_amount' => 120, 'inactivity_notice_amount' => 7, 'deletion_grace_amount' => 7])
            ->callAction('save')
            ->assertNotified(__('filament.privacy_settings.saved'));

        $this->assertSame(120, app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::EmailLog)?->amount);
    }

    /** The error first: nobody accepts losing data for a value that cannot be saved */
    public function test_a_value_out_of_bounds_is_told_before_asking_anything(): void
    {
        $this->page()
            ->fillForm(['email_log_amount' => 31, 'former_members_amount' => 0])
            ->callAction('save')
            ->assertHasFormErrors(['former_members_amount'], 'form');

        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_the_browser_cannot_save_on_its_own_and_skip_the_box(): void
    {
        $page = $this->page()->fillForm(['account_inactivity_enabled' => false]);

        // Only the action saves: `$wire.save(true)` would otherwise switch a period off unaccepted
        foreach (['save', 'persist'] as $method) {
            try {
                $page->call($method, true);
                $this->fail("{$method}() is callable from the browser");
            } catch (MethodNotFoundException) {
                // expected
            }
        }

        $this->assertNotNull(app(RetentionPolicyInterface::class)->accountInactivity());
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_what_the_page_knows_about_the_stored_periods_cannot_be_changed_from_the_browser(): void
    {
        $page = $this->page();

        foreach (['unreadable' => true, 'disabledPeriods' => ['guest_anonymization'], 'loaded' => []] as $property => $value) {
            try {
                $page->set($property, $value);
                $this->fail("{$property} can be changed from the browser");
            } catch (CannotUpdateLockedPropertyException $exception) {
                $this->assertStringContainsString($property, $exception->getMessage());
            }
        }

        $page->assertSet('unreadable', false)->assertSet('disabledPeriods', []);
    }

    public function test_saving_checks_the_permission_again(): void
    {
        $page = $this->page()->fillForm(['deletion_grace_amount' => 21]);
        $this->admin->roles()->detach();
        app(AuthorizationServiceInterface::class)->invalidateCacheFor($this->admin);

        // The action runs at once (nothing is being switched off), straight into the check
        $page->call('mountAction', 'save')->assertForbidden();

        $this->assertSame(14, app(RetentionPolicyInterface::class)->deletionGrace()->amount);
    }

    public function test_an_unreadable_policy_is_said_and_never_overwritten(): void
    {
        app(SettingsServiceInterface::class)->set(RetentionSettingsStore::SETTING_KEY, 'not json');

        $this->page()
            ->assertSee(__('filament.privacy_settings.unreadable.heading'))
            ->assertActionHidden('save');

        $this->assertSame('not json', app(SettingsServiceInterface::class)->getStored(RetentionSettingsStore::SETTING_KEY));
    }

    public function test_a_failing_database_is_said_and_leaves_nothing_to_save(): void
    {
        // Only the periods' own read fails: dropping the table would abort the whole transaction on PostgreSQL
        $settings = $this->createStub(SettingsServiceInterface::class);
        $settings->method('getStored')->willThrowException(new RuntimeException('SQLSTATE[08006] connection lost'));
        $this->app->when(RetentionSettingsStore::class)->needs(SettingsServiceInterface::class)->give(static fn (): SettingsServiceInterface => $settings);

        $this->page()
            ->assertSee(__('filament.privacy_settings.unreadable.heading'))
            ->assertDontSee(__('filament.privacy_settings.periods.deletion_grace.description'))
            ->assertActionHidden('save');
    }

    public function test_saving_without_changes_writes_nothing_and_says_so(): void
    {
        $this->page()
            ->callAction('save')
            ->assertNotified(__('filament.privacy_settings.nothing_to_save'));

        $this->assertFalse(SettingModel::query()->where('key', RetentionSettingsStore::SETTING_KEY)->exists());
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_a_page_opened_before_another_change_never_undoes_it(): void
    {
        $page = $this->page();
        // Somebody else switches the guests' period off and lengthens the notice meanwhile
        $this->otherAdminSaves([
            'guest_anonymization' => new RetentionSetting(90, false),
            'inactivity_notice' => new RetentionSetting(45, true),
        ], riskAccepted: true);

        $page->fillForm(['deletion_grace_amount' => 21])
            ->callAction('save')
            ->assertNotified(__('filament.privacy_settings.saved'));

        $policy = app(RetentionPolicyInterface::class);
        $this->assertNull($policy->guestAnonymization());
        $this->assertSame(45, $policy->inactivityNotice()->amount);
        $this->assertSame(21, $policy->deletionGrace()->amount);
        // And the page now shows what is stored
        $page->assertFormSet(['guest_anonymization_enabled' => false, 'inactivity_notice_amount' => 45]);
    }

    /**
     * @return array<string, array{RetentionPeriodKey}>
     */
    public static function periodsThatMayBeOff(): array
    {
        $periods = [];
        foreach (RetentionPeriodKey::cases() as $key) {
            if ($key->canBeDisabled()) {
                $periods[$key->value] = [$key];
            }
        }

        return $periods;
    }

    /**
     * A page opened before the version that lets a period be off has no switch for it (core#1236): its
     * missing value is a period nobody touched, never one switched off without the dialog saying so.
     */
    #[DataProvider('periodsThatMayBeOff')]
    public function test_a_page_without_the_switch_of_a_period_never_switches_it_off(RetentionPeriodKey $key): void
    {
        // With the box: only what the dialog said is saved
        $this->pageWithoutTheSwitchOf($key)
            ->set('data.email_log_amount', 31)
            ->mountAction('save')
            ->assertMountedActionModalSee('"Registro de correos enviados", de 90 días a 31 días')
            ->assertMountedActionModalDontSee('Vas a desactivar')
            ->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified(__('filament.privacy_settings.saved'));

        $this->assertNotNull(app(RetentionPolicyInterface::class)->period($key));
        $this->assertSame(['email_log'], PrivacyRetentionChangeModel::query()->pluck('period')->all());

        // Without it: what was changed is saved, not refused for something nobody asked for
        $this->pageWithoutTheSwitchOf($key)
            ->set('data.deletion_grace_amount', 21)
            ->callAction('save')
            ->assertNotified(__('filament.privacy_settings.saved'));

        $this->assertNotNull(app(RetentionPolicyInterface::class)->period($key));
        $this->assertSame(21, app(RetentionPolicyInterface::class)->deletionGrace()->amount);
    }

    #[DataProvider('periodsThatMayBeOff')]
    public function test_a_page_without_the_switch_of_a_period_that_is_off_leaves_it_off(RetentionPeriodKey $key): void
    {
        $this->otherAdminSaves([$key->value => new RetentionSetting($key->defaultAmount(), false)], riskAccepted: true);

        $this->pageWithoutTheSwitchOf($key)
            ->set('data.deletion_grace_amount', 21)
            ->callAction('save')
            ->assertNotified(__('filament.privacy_settings.saved'));

        $this->assertNull(app(RetentionPolicyInterface::class)->period($key));
        $this->assertSame(21, app(RetentionPolicyInterface::class)->deletionGrace()->amount);
    }

    /**
     * @return array<string, array{RetentionPeriodKey}>
     */
    public static function everyPeriod(): array
    {
        $periods = [];
        foreach (RetentionPeriodKey::cases() as $key) {
            $periods[$key->value] = [$key];
        }

        return $periods;
    }

    /**
     * A page opened before the version that brings a period knows nothing of it (core#1194): what is typed
     * there is never dropped in silence, whatever else was changed.
     */
    #[DataProvider('everyPeriod')]
    public function test_a_page_opened_before_a_period_existed_saves_nothing_and_says_so(RetentionPeriodKey $key): void
    {
        $page = $this->pageFromBefore($key)
            // Shortening another one asks nothing: there is nothing to accept yet
            ->set($key === RetentionPeriodKey::EmailLog ? 'data.former_members_amount' : 'data.email_log_amount', $key === RetentionPeriodKey::EmailLog ? 5 : 31)
            ->set("data.{$key->value}_amount", $key->maximum())
            ->callAction('save')
            ->assertActionNotMounted()
            ->assertNotified(__('filament.privacy_settings.outdated'));

        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());

        // Loaded again with what is stored, so the next try is an ordinary one
        $page->assertFormSet(["{$key->value}_amount" => $key->defaultAmount(), 'email_log_amount' => 90])
            ->set("data.{$key->value}_amount", $key->maximum())
            ->callAction('save')
            ->assertNotified(__('filament.privacy_settings.saved'));
        $this->assertSame($key->maximum(), app(RetentionPolicyInterface::class)->period($key)?->amount);
    }

    public function test_a_page_opened_before_a_period_existed_says_so_with_that_field_empty_too(): void
    {
        $this->pageFromBefore(RetentionPeriodKey::ArchivedContacts)
            ->set('data.deletion_grace_amount', 21)
            ->callAction('save')
            ->assertHasNoFormErrors()
            ->assertNotified(__('filament.privacy_settings.outdated'));

        $this->assertSame(14, app(RetentionPolicyInterface::class)->deletionGrace()->amount);
    }

    public function test_a_period_changed_by_somebody_else_meanwhile_is_not_saved_over(): void
    {
        $page = $this->page();
        $this->otherAdminSaves(['deletion_grace' => new RetentionSetting(20, true)]);

        $page->fillForm(['deletion_grace_amount' => 21])
            ->callAction('save')
            ->assertNotified(__('filament.privacy_settings.changed_meanwhile', ['period' => 'Plazo de gracia de la baja']))
            // Reloaded with what is stored now, so the person sees it before trying again
            ->assertFormSet(['deletion_grace_amount' => 20]);

        $this->assertSame(20, app(RetentionPolicyInterface::class)->deletionGrace()->amount);
    }

    public function test_the_history_table_fits_narrow_screens(): void
    {
        /** @var PrivacySettings $page */
        $page = $this->page()->instance();
        $table = $page->getTable();

        $this->assertSame(
            ['period' => null, 'created_at' => 'xl', 'actor_name' => 'xl'],
            array_map(static fn (Column $column): ?string => $column->getVisibleFrom(), $table->getColumns()),
        );
        $period = $table->getColumn('period');
        $this->assertInstanceOf(TextColumn::class, $period);
        $this->assertTrue($period->canWrap());

        // Hidden columns stay readable: the eye icon, the only row action
        $actions = $table->getRecordActions();
        $this->assertCount(1, $actions);
        $this->assertInstanceOf(Action::class, $actions[0]);
        $this->assertSame(RowDetailsAction::NAME, $actions[0]->getName());
        $this->assertTrue($actions[0]->isIconButton());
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
     * @param  array<string, RetentionSetting>  $settings
     */
    private function otherAdminSaves(array $settings, bool $riskAccepted = false): void
    {
        $service = app(RetentionPolicySettingsInterface::class);
        $service->save($settings, (string) UserModel::factory()->admin()->create()->id, $riskAccepted, $service->current());
    }

    public function test_saving_says_that_the_published_policy_changes_at_once_also_after_the_dialog(): void
    {
        $saved = Notification::make()
            ->title(__('filament.privacy_settings.saved'))
            ->body(__('filament.privacy_settings.saved_body'))
            ->success();

        $this->page()->fillForm(['deletion_grace_amount' => 21])->callAction('save')->assertNotified($saved);

        $this->page()
            ->fillForm(['email_log_amount' => 31])
            ->callAction('save', data: ['confirmation' => true])
            ->assertNotified($saved);
    }

    public function test_saving_refreshes_every_legal_text_in_the_search_index(): void
    {
        $indexer = Mockery::spy(SearchIndexerInterface::class);
        $this->app->instance(SearchIndexerInterface::class, $indexer);

        $this->page()
            ->fillForm(['email_log_amount' => 31])
            ->callAction('save', data: ['confirmation' => true]);

        foreach (['politica-de-privacidad', 'aviso-legal', 'politica-de-cookies', 'terminos-y-condiciones'] as $slug) {
            $indexer->shouldHaveReceived('refresh')->with('pages', $slug)->once();
        }
    }

    /**
     * @return Testable<PrivacySettings>
     */
    private function pageFromBefore(RetentionPeriodKey $key): Testable
    {
        $before = true;
        Livewire::listen('dehydrate', static function (object $component) use ($key, &$before): void {
            // Only as it was first drawn: what the browser keeps of it is locked
            if ($before && $component instanceof PrivacySettings) {
                $before = false;
                unset($component->loaded[$key->value], $component->data["{$key->value}_amount"], $component->data["{$key->value}_enabled"]);
            }
        });

        return $this->page();
    }

    /**
     * @return Testable<PrivacySettings>
     */
    private function pageWithoutTheSwitchOf(RetentionPeriodKey $key): Testable
    {
        $page = $this->page();
        $data = $page->instance()->data ?? [];
        unset($data[$key->value.'_enabled']);

        return $page->set('data', $data);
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
