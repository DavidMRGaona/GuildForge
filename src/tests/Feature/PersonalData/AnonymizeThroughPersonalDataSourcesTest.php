<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UninstalledModuleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\OffersPersonalDataSources;
use Tests\TestCase;

/**
 * Anonymizing an account erases it from every personal data source (core#1055), the modules' too,
 * and nothing at all when one of them fails: the panel then names the sources to fix.
 */
final class AnonymizeThroughPersonalDataSourcesTest extends TestCase
{
    use LazilyRefreshDatabase;
    use OffersPersonalDataSources;

    public function test_anonymizing_asks_every_source_with_the_verified_address(): void
    {
        $source = $this->moduleSource();
        $user = UserModel::factory()->create(['email' => 'Ana.Prueba@Example.org', 'email_verified_at' => now()]);

        $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);

        $this->assertCount(1, $source->erased);
        $this->assertSame(strtolower((string) $user->id), $source->erased[0]->userId());
        $this->assertSame('ana.prueba@example.org', $source->erased[0]->email());
        $user->refresh();
        $this->assertNotNull($user->anonymized_at);
        $this->assertSame('anonymized_'.$user->id.'@anonymous.local', $user->email);
    }

    public function test_a_failing_source_leaves_the_account_as_it_was(): void
    {
        $this->moduleSource(static fn (): never => throw new RuntimeException('forum down'));
        $user = UserModel::factory()->create(['name' => 'Ana Prueba']);
        $user->roles()->attach($this->memberRoleId());
        // Data of core sources that are erased before the module's one fails
        DB::table('user_mail_preferences')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'category' => 'core.account', 'enabled' => false, 'digest' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_mail_subject_mutes')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'subject_type' => 'core.conversation', 'subject_id' => 'x', 'label' => 'Conversación', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotNull(UserProfileModel::query()->find($user->id), 'The profile is created with the account.');

        try {
            $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);
            $this->fail('A failing source must stop the anonymization.');
        } catch (PersonalDataErasureFailedException $exception) {
            $this->assertSame(['forum.posts'], $exception->failedSources);
            $this->assertStringNotContainsString('Ana', $exception->getMessage());
        }

        $user->refresh();
        $this->assertNull($user->anonymized_at);
        $this->assertSame('Ana Prueba', $user->name);
        $this->assertSame(1, $user->roles()->count(), 'The roles come back with the rest.');
        $this->assertDatabaseHas('user_mail_preferences', ['user_id' => $user->id]);
        $this->assertDatabaseHas('user_mail_subject_mutes', ['user_id' => $user->id]);
        $this->assertNotNull(UserProfileModel::query()->find($user->id), 'What earlier sources erased comes back.');
    }

    public function test_a_source_that_cannot_be_built_stops_every_anonymization(): void
    {
        $this->app->bind('broken-personal-data-source', static fn (): never => throw new RuntimeException('down'));
        $this->app->make(PersonalDataSourceRegistryInterface::class)->register('broken-personal-data-source', 'forum');
        $user = UserModel::factory()->create();

        $this->expectException(PersonalDataErasureFailedException::class);

        $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);
    }

    public function test_the_panel_names_the_failing_sources(): void
    {
        Filament::setCurrentPanel('admin');
        app()->setLocale('es');
        $this->moduleSource(static fn (): never => throw new RuntimeException('forum down'));
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = UserModel::factory()->create(['name' => 'Ana Prueba']);
        $user->delete();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('anonymize', ['confirmation' => true])
            ->assertNotified(__('filament.users.actions.anonymizeFailed', ['sources' => 'forum.posts']));

        $this->assertNull($user->refresh()->anonymized_at);
    }

    public function test_anonymizing_returns_the_modules_left_out(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'surveys', 'installed_at' => now()]);
        $user = UserModel::factory()->create();

        $result = $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);

        $this->assertSame(['surveys'], $result->inactiveModules);
        $this->assertNotNull($user->refresh()->anonymized_at, 'Warned, never blocked.');
    }

    public function test_the_panel_warns_before_and_after_about_modules_that_keep_their_data(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'surveys', 'installed_at' => now()]);
        $user = $this->deactivatedAccountInThePanel();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->mountAction('anonymize')
            ->assertMountedActionModalSee([__('filament.users.actions.anonymizeModal.inactiveModules', ['modules' => 'surveys']), 'Reactívalos antes'])
            ->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertNotified(Notification::make()
                ->title(__('filament.users.actions.anonymized'))
                ->body($this->paragraphs(__('filament.users.actions.anonymizedWithInactiveModules', ['modules' => 'surveys'])))
                ->warning()
                ->persistent());

        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    public function test_the_panel_tells_uninstalled_modules_apart_before_and_names_them_after(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'surveys', 'installed_at' => now()]);
        UninstalledModuleModel::query()->create(['name' => 'game-tables', 'display_name' => 'Mesas de juego', 'uninstalled_at' => now()]);
        $user = $this->deactivatedAccountInThePanel();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->mountAction('anonymize')
            ->assertMountedActionModalSee([
                __('filament.users.actions.anonymizeModal.inactiveModules', ['modules' => 'surveys']),
                __('filament.users.actions.anonymizeModal.uninstalledModules', ['modules' => 'Mesas de juego']),
                'Vuelve a instalarlos',
            ])
            ->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertNotified(Notification::make()
                ->title(__('filament.users.actions.anonymized'))
                ->body($this->paragraphs(__('filament.users.actions.anonymizedWithInactiveModules', ['modules' => 'Mesas de juego, surveys'])))
                ->warning()
                ->persistent());

        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    public function test_the_users_table_warns_before_too_also_when_the_person_has_content(): void
    {
        ModuleModel::factory()->disabled()->create(['name' => 'surveys', 'installed_at' => now()]);
        $user = $this->deactivatedAccountInThePanel();
        ArticleModel::factory()->create(['author_id' => $user->id]);

        Livewire::test(ListUsers::class)
            ->filterTable('trashed', true)
            ->mountAction(TestAction::make('anonymize')->table($user))
            ->assertMountedActionModalSee(__('filament.users.actions.anonymizeModal.inactiveModules', ['modules' => 'surveys']));
    }

    /** core#1059: from either page, only with the box, and written down for the administration */
    public function test_it_needs_the_box_and_is_written_down_from_the_user_page_and_the_table(): void
    {
        $fromPage = $this->deactivatedAccountInThePanel();

        Livewire::test(EditUser::class, ['record' => $fromPage->getRouteKey()])
            ->callAction('anonymize')
            ->assertHasActionErrors(['confirmation']);
        $this->assertNull($fromPage->refresh()->anonymized_at);
        $this->assertDatabaseCount('personal_data_requests', 0);

        Livewire::test(EditUser::class, ['record' => $fromPage->getRouteKey()])->callAction('anonymize', ['confirmation' => true]);
        $this->assertDatabaseHas('personal_data_requests', ['user_id' => $fromPage->id, 'action' => 'erased', 'actor_id' => auth()->id()]);

        $fromTable = UserModel::factory()->create();
        $fromTable->delete();
        Livewire::test(ListUsers::class)
            ->filterTable('trashed', true)
            ->callAction(TestAction::make('anonymize')->table($fromTable), ['confirmation' => true]);
        $this->assertNotNull($fromTable->refresh()->anonymized_at);
        $this->assertDatabaseHas('personal_data_requests', ['user_id' => $fromTable->id]);
    }

    public function test_the_panel_says_what_somebody_still_has_to_look_into(): void
    {
        $user = $this->deactivatedAccountInThePanel();
        $this->moduleSource(static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Varias personas usan este email.'));

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('anonymize', ['confirmation' => true])
            ->assertNotified(Notification::make()
                ->title(__('filament.users.actions.anonymized'))
                ->body($this->paragraphs(__('filament.users.actions.anonymizedToReview', ['source' => 'Datos de prueba', 'reason' => 'Varias personas usan este email.'])))
                ->warning()
                ->persistent());
    }

    /** core#1381 */
    public function test_the_panel_says_that_the_rest_went_when_only_a_part_waits(): void
    {
        $user = $this->deactivatedAccountInThePanel();
        $this->moduleSource(static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Un teléfono está escrito junto a otros.', restErased: true));

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('anonymize', ['confirmation' => true])
            ->assertNotified(Notification::make()
                ->title(__('filament.users.actions.anonymized'))
                ->body($this->paragraphs('Queda por revisar una parte de "Datos de prueba": no se puede saber de quién es. Lo demás ya está borrado. Motivo: Un teléfono está escrito junto a otros.'))
                ->warning()
                ->persistent());
    }

    public function test_the_panel_gives_the_note_for_whoever_answers_apart_from_the_reason(): void
    {
        $user = $this->deactivatedAccountInThePanel();
        $this->moduleSource(static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), 'Varias personas usan este email.', 'Hay tres fichas. Aclara en Contactos de quién es cada una.'));

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('anonymize', ['confirmation' => true])
            ->assertNotified(Notification::make()
                ->title(__('filament.users.actions.anonymized'))
                ->body($this->paragraphs(__('filament.users.actions.anonymizedToReview', ['source' => 'Datos de prueba', 'reason' => 'Varias personas usan este email.']), 'Solo para ti: Hay tres fichas. Aclara en Contactos de quién es cada una.'))
                ->warning()
                ->persistent());
    }

    /** The panel draws the text of a notice as HTML, and these come from modules and from what people wrote */
    public function test_the_notice_draws_names_reasons_and_notes_as_text(): void
    {
        $user = $this->deactivatedAccountInThePanel();
        $hostile = '<b>%s</b><a href="https://example.org">x</a>';
        $this->offerPersonalData(
            new FakePersonalDataSource('contacts.people', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::tomorrow(), sprintf($hostile, 'motivo'), sprintf($hostile, 'nota')), label: sprintf($hostile, 'contactos')),
            new FakePersonalDataSource('minutes.names', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedIndefinitely(sprintf($hostile, 'actas')), label: sprintf($hostile, 'actas')),
        );
        $this->withInactiveModules([], uninstalled: [sprintf($hostile, 'tablón')]);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->callAction('anonymize', ['confirmation' => true]);

        $this->app->make(NotificationMailbox::class)->flush();
        $panel = new Notifications;
        $panel->mount();
        $panel->pullNotifications();
        $drawn = (string) str((string) $panel->notifications->sole()->toEmbeddedHtml())->after('fi-no-notification-body')->before('</div>');
        $this->assertSame(4, substr_count($drawn, '<p'), 'The reason, the note, what stays without an end and the module, each apart.');
        $this->assertStringNotContainsString('<b>', $drawn);
        $this->assertStringNotContainsString('<a', $drawn);
        foreach (['motivo', 'nota', 'contactos', 'actas', 'tablón'] as $value) {
            $this->assertStringContainsString(sprintf($hostile, $value), html_entity_decode($drawn, ENT_QUOTES), 'It reads as it was written.');
        }
        $this->assertStringContainsString('<p>Solo para ti: &lt;b&gt;nota', $drawn);
    }

    public function test_the_dialog_says_when_the_modules_cannot_be_read(): void
    {
        $modules = Mockery::mock(InactiveModulesInterface::class);
        $modules->shouldReceive('read')->andThrow(new RuntimeException('unreadable'));
        $this->app->instance(InactiveModulesInterface::class, $modules);
        $user = $this->deactivatedAccountInThePanel();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->mountAction('anonymize')
            ->assertMountedActionModalSee(__('filament.users.actions.anonymizeModal.modulesUnreadable'));
    }

    public function test_the_panel_says_when_the_stored_address_could_not_be_read_without_showing_it(): void
    {
        $user = $this->deactivatedAccountInThePanel();
        DB::table('users')->where('id', $user->id)->update(['email' => 'unreadable-address']);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('anonymize', ['confirmation' => true])
            ->assertNotified(Notification::make()
                ->title(__('filament.users.actions.anonymized'))
                ->body($this->paragraphs(__('filament.users.actions.anonymizedWithUnreadableAddress')))
                ->warning()
                ->persistent());

        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    public function test_the_panel_names_before_and_after_the_modules_that_declared_nothing(): void
    {
        $this->app->make(PersonalDataSourceRegistryInterface::class)->markUndeclared('tournaments');
        $user = $this->deactivatedAccountInThePanel();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->mountAction('anonymize')
            ->assertMountedActionModalSee(__('filament.users.actions.anonymizeModal.undeclaredModules', ['modules' => 'tournaments']))
            ->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertNotified(Notification::make()
                ->title(__('filament.users.actions.anonymized'))
                ->body($this->paragraphs(__('filament.users.actions.anonymizedWithUndeclaredModules', ['modules' => 'tournaments'])))
                ->warning()
                ->persistent());

        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    /** core#1236: nobody else will ever tell them that it is still there */
    public function test_the_panel_says_what_is_kept_without_an_end_and_why(): void
    {
        $this->moduleSource(static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedIndefinitely('La asociación conserva el nombre de quienes han sido socios.'));
        $user = $this->deactivatedAccountInThePanel();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('anonymize', ['confirmation' => true])
            ->assertNotified(Notification::make()
                ->title('Usuario anonimizado')
                ->body($this->paragraphs('Se conservan datos sin fecha de fin en "Datos de prueba". Motivo: La asociación conserva el nombre de quienes han sido socios.'))
                ->warning()
                ->persistent());

        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    public function test_what_is_kept_until_a_day_is_told_as_before(): void
    {
        $this->moduleSource(static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(now()->addYears(6), 'Ley'));
        $user = $this->deactivatedAccountInThePanel();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('anonymize', ['confirmation' => true])
            ->assertNotified(Notification::make()->title('Usuario anonimizado')->success());
    }

    /** What the panel says, a paragraph for each thing, as it is drawn: escaped */
    private function paragraphs(string ...$texts): string
    {
        return implode('', array_map(static fn (string $text): string => '<p>'.e($text).'</p>', $texts));
    }

    private function deactivatedAccountInThePanel(): UserModel
    {
        Filament::setCurrentPanel('admin');
        app()->setLocale('es');
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = UserModel::factory()->create();
        $user->delete();

        return $user;
    }

    /**
     * @param  (\Closure(PersonalDataSubject): PersonalDataErasureDTO)|null  $erase
     */
    private function moduleSource(?\Closure $erase = null): FakePersonalDataSource
    {
        $source = new FakePersonalDataSource('forum.posts', erase: $erase);
        $this->app->instance('forum-posts-personal-data-source', $source);
        $this->app->make(PersonalDataSourceRegistryInterface::class)->register('forum-posts-personal-data-source', 'forum');

        return $source;
    }

    private function memberRoleId(): string
    {
        return (string) DB::table('roles')->where('name', 'member')->value('id');
    }
}
