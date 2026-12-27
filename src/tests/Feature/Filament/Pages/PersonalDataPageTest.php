<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\TwoFactor\Services\TwoFactorServiceInterface;
use App\Domain\PersonalData\Requests\PersonalDataRequestRules;
use App\Domain\TwoFactor\Exceptions\TwoFactorException;
use App\Domain\TwoFactor\TwoFactorFailure;
use App\Filament\Pages\PersonalDataPage;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\SourceReadingWatch;
use App\Notifications\PersonalData\PersonalDataCopyMadeNotification;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\PreparesDataExports;
use Tests\TestCase;

/**
 * «Datos personales» (core#1059): says whose the data is, never what it is, and hands it over or erases
 * it only with the password, the second factor and the box, all checked on the server.
 */
final class PersonalDataPageTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PreparesDataExports;

    private const string ADDRESS = 'lucia.ferrer@example.org';

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        $this->useDataExportsDisk();
        $this->offerPersonalData(
            new FakePersonalDataSource('forum.posts', static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 1], [new PersonalDataRecordDTO('Texto privado', [])]), static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::anonymized(), label: 'Mensajes del foro'),
            new FakePersonalDataSource('memberships.member', static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 1], [new PersonalDataRecordDTO('Ficha', [])]), static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(CarbonImmutable::parse('2033-03-01'), 'La ley obliga a conservar tu ficha.'), label: 'Ficha de socio'),
            new FakePersonalDataSource('surveys.answers', label: 'Encuestas'),
        );
        $this->admin = UserModel::factory()->admin()->create(['password' => 'secreta-123']);
        $this->actingAs($this->admin);
    }

    public function test_it_sits_in_people_and_only_the_administration_opens_it(): void
    {
        $this->assertSame(PanelNavigationGroup::People->getLabel(), PersonalDataPage::getNavigationGroup());
        $this->assertStringEndsWith('/admin/datos-personales', PersonalDataPage::getUrl());
        $this->get(PersonalDataPage::getUrl())->assertOk()->assertSee('Datos personales');

    }

    public function test_nobody_else_opens_it(): void
    {
        $this->actingAs(UserModel::factory()->editor()->create());

        $this->get(PersonalDataPage::getUrl())->assertForbidden();
    }

    public function test_it_says_whose_the_address_is_and_where_there_is_something(): void
    {
        $this->searched()
            ->assertSee('Ninguna cuenta ha verificado este email')
            ->assertSee('Mensajes del foro')
            ->assertSee('1 registro')
            ->assertSee('Sin datos en: Encuestas.')
            ->assertDontSee('Texto privado');

        $user = $this->person();
        $this->searched()
            ->assertSee('Es el email verificado de una cuenta')
            ->assertSeeHtml(e(UserResource::getUrl('edit', ['record' => $user->id])));
    }

    public function test_an_account_that_did_not_confirm_the_address_is_pointed_at_and_left_out(): void
    {
        $user = $this->person(['email_verified_at' => null]);

        $this->searched()
            ->assertSee('Ninguna cuenta ha verificado este email')
            ->assertSee('Hay una cuenta con este email sin confirmar')
            ->assertSeeHtml(e(UserResource::getUrl('edit', ['record' => $user->id])));
    }

    public function test_it_opens_on_an_account_by_its_id(): void
    {
        $user = $this->person(['email_verified_at' => null]);

        Livewire::withQueryParams([PersonalDataPage::ACCOUNT_PARAMETER => (string) $user->id])
            ->test(PersonalDataPage::class)
            ->assertSee('Solo los datos de la cuenta')
            ->assertSet('found.userId', (string) $user->id);
    }

    public function test_the_user_page_links_to_it_without_the_address(): void
    {
        $user = $this->person();

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->assertActionVisible('personalData')
            ->assertActionHasUrl('personalData', PersonalDataPage::getUrl([PersonalDataPage::ACCOUNT_PARAMETER => (string) $user->id]));
        $this->assertStringNotContainsString('lucia', PersonalDataPage::getUrl([PersonalDataPage::ACCOUNT_PARAMETER => (string) $user->id]));
    }

    /** core#1093: the page that died could not say it, so the next one does, with the name people read */
    public function test_it_says_where_it_stopped_the_last_time(): void
    {
        Livewire::test(PersonalDataPage::class)->assertDontSee('La web se paró');
        $this->travelTo('2026-12-27 11:30:00');
        $watch = $this->app->make(SourceReadingWatch::class);
        $watch->during('forum.posts', static fn () => $watch->ended());

        Livewire::test(PersonalDataPage::class)
            ->assertSee('La web se paró al consultar datos personales')
            ->assertSee('27/12/2026')
            ->assertSee('mientras consultaba "Mensajes del foro"');
    }

    public function test_what_is_not_an_address_and_a_failing_source_are_told(): void
    {
        $this->searched('lucia')->assertNotified('Escribe un email válido.')->assertSet('found', null);

        $this->offerPersonalData(new FakePersonalDataSource('forum.posts', static fn (): never => throw new RuntimeException(self::ADDRESS)));
        $this->searched()->assertSet('found', null)->assertNotified(__('personal_data.requests.refused.personal_data_unavailable'));
    }

    // Copies

    public function test_a_copy_is_downloaded_named_by_the_day_and_written_down(): void
    {
        NotificationFacade::fake();
        $this->travelTo('2026-12-24 12:00:00');

        $this->searched()
            ->callAction('export', ['current_password' => 'secreta-123', 'tell' => true])
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('datos-personales-2026-12-24.zip');

        $this->assertSame([], $this->filesOnDisk());
        $this->assertSame((string) $this->admin->id, PersonalDataRequestModel::query()->sole()->actor_id);
        NotificationFacade::assertSentOnDemand(PersonalDataCopyMadeNotification::class);
    }

    /** core#1155 */
    public function test_whoever_makes_the_copy_is_told_of_the_files_that_do_not_fit(): void
    {
        $file = new PersonalDataAttachmentDTO('video.mp4', 'video/mp4', PersonalDataRequestRules::MAX_COPY_BYTES + 1, static fn (): null => null);
        $this->offerPersonalData(new FakePersonalDataSource('surveys.answers', static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['answers' => [1]], [new PersonalDataRecordDTO('Respuesta', [], [$file, $file])])));

        $this->searched()->callAction('export', ['current_password' => 'secreta-123', 'tell' => false])
            ->assertHasNoActionErrors()
            ->assertFileDownloaded();

        $this->app->make(NotificationMailbox::class)->flush();
        $panel = new Notifications;
        $panel->mount();
        $panel->pullNotifications();
        $notice = (string) $panel->notifications->sole()->toEmbeddedHtml();
        $this->assertStringContainsString('2 archivos no caben en la copia.', $notice);
        $this->assertStringNotContainsString('video.mp4', $notice);
        Livewire::test(PersonalDataPage::class)->assertSee('Sin incluir: 2 archivos que no cabían');
    }

    public function test_whoever_unticks_the_box_tells_nobody(): void
    {
        NotificationFacade::fake();

        $this->searched()->callAction('export', ['current_password' => 'secreta-123', 'tell' => false])->assertHasNoActionErrors();

        NotificationFacade::assertNothingSent();
        $this->assertDatabaseCount('personal_data_requests', 1);
    }

    public function test_a_wrong_password_does_nothing_and_never_comes_back_in_the_page(): void
    {
        foreach (['export' => [], 'erase' => ['confirmation' => true]] as $action => $data) {
            $page = $this->searched()
                ->callAction($action, ['current_password' => 'otra-clave-mala', ...$data])
                ->assertHasActionErrors(['current_password']);
            $this->assertStringNotContainsString('otra-clave-mala', (string) json_encode($page->get('mountedActions')));
        }

        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    public function test_attempts_share_the_limit_of_the_account_settings(): void
    {
        foreach (range(1, 6) as $ignored) {
            RateLimiter::hit(md5('two-factor-manage'.'user:'.$this->admin->id));
        }

        $this->searched()
            ->callAction('export', ['current_password' => 'secreta-123'])
            ->assertHasActionErrors(['current_password']);

        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    public function test_with_two_factor_on_a_code_is_asked_for_after_the_password(): void
    {
        $twoFactor = $this->twoFactorOn();
        $twoFactor->shouldReceive('verify')->with((string) $this->admin->id, '000000')->once()->andReturn(false);
        $twoFactor->shouldReceive('verify')->with((string) $this->admin->id, '123456')->once()->andReturn(true);

        // A wrong password never uses a code up
        $this->searched()->callAction('export', ['current_password' => 'mala', 'code' => '123456'])->assertHasActionErrors(['current_password']);
        $this->searched()->callAction('export', ['current_password' => 'secreta-123', 'code' => '000000'])->assertHasActionErrors(['code']);
        $this->assertDatabaseCount('personal_data_requests', 0);
        $this->searched()->callAction('export', ['current_password' => 'secreta-123', 'code' => '123456'])->assertHasNoActionErrors();
        $this->assertDatabaseCount('personal_data_requests', 1);
    }

    public function test_nothing_goes_on_when_the_second_factor_cannot_be_read(): void
    {
        $twoFactor = Mockery::mock(TwoFactorServiceInterface::class);
        $twoFactor->shouldReceive('isEnabled')->andThrow(TwoFactorException::because(TwoFactorFailure::Unavailable));
        $twoFactor->shouldReceive('enabledAmong')->andReturn([]);
        $this->app->instance(TwoFactorServiceInterface::class, $twoFactor);

        $this->searched()->mountAction('erase')->assertActionNotMounted()
            ->assertNotified(__('personal_data.requests.refused.two_factor_unavailable'));
    }

    // Erasing

    public function test_the_dialog_says_what_goes_and_what_stays_and_why(): void
    {
        $this->person();

        $this->searched()
            ->mountAction('erase')
            ->assertMountedActionModalSee(['Mensajes del foro', 'Ficha de socio', 'La ley obliga a conservar tu ficha.', '01/03/2033', 'sin plazo para arrepentirse']);

        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    public function test_the_dialog_and_the_log_say_at_least_until_when(): void
    {
        $this->offerPersonalData(
            new FakePersonalDataSource('transparency.board', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedAtLeastUntil(CarbonImmutable::parse('2033-03-01'), 'El cargo sigue vigente.'), label: 'Junta directiva'),
            new FakePersonalDataSource('memberships.member', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(CarbonImmutable::parse('2034-04-02'), 'La ley obliga.'), label: 'Ficha de socio'),
        );

        $this->searched()
            ->mountAction('erase')
            ->assertMountedActionModalSee(['Al menos hasta el 01/03/2033.', 'Fecha: 02/04/2034.'])
            ->assertMountedActionModalDontSee(['Fecha: 01/03/2033', 'Al menos hasta el 02/04/2034'])
            ->setActionData(['current_password' => 'secreta-123', 'confirmation' => true])
            ->callMountedAction()
            ->assertSee('Al menos hasta el 01/03/2033.')
            ->assertSee('Junta directiva (al menos hasta el 01/03/2033)')
            ->assertSee('Ficha de socio (hasta el 02/04/2034)');
    }

    /** Entries written before core#1165 do not say it */
    public function test_older_entries_of_the_log_are_told_as_before(): void
    {
        PersonalDataRequestModel::query()->create([
            'action' => 'erased',
            'actor_id' => $this->admin->id,
            'kept' => [['source' => 'memberships.member', 'until' => '2033-03-01', 'review' => false]],
            'modules_left_out' => ['inactive' => [], 'uninstalled' => [], 'undeclared' => []],
        ]);

        Livewire::test(PersonalDataPage::class)->assertSee('Ficha de socio (hasta el 01/03/2033)');
    }

    /** core#1381: all that was surely theirs goes, and only what could not be told apart waits */
    public function test_the_page_says_that_the_rest_goes_when_only_a_part_waits(): void
    {
        $person = static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 1], [new PersonalDataRecordDTO('Contacto', [])]);
        $this->offerPersonalData(new FakePersonalDataSource(
            'contacts.people',
            $person,
            static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::parse('2033-03-01'), 'Un teléfono está escrito junto a otros.', restErased: true),
            label: 'Contactos',
        ));

        $this->searched()
            ->mountAction('erase')
            ->assertMountedActionModalSee(['Contactos (menos una parte)', 'Se borra todo menos una parte', 'Un teléfono está escrito junto a otros.'])
            ->assertMountedActionModalDontSee(['No se ha encontrado nada que borrar', 'No se toca hasta que alguien lo revise'])
            ->setActionData(['current_password' => 'secreta-123', 'confirmation' => true])
            ->callMountedAction()
            ->assertNotified(Notification::make()
                ->title('Datos borrados en parte')
                ->body(__('filament.data_requests.erase.pending_help'))
                ->warning()
                ->persistent())
            ->assertSee('Contactos (borrado menos una parte, por revisar)');
    }

    public function test_each_kind_of_review_has_its_own_heading(): void
    {
        $day = CarbonImmutable::parse('2033-03-01');
        $this->offerPersonalData(
            new FakePersonalDataSource('contacts.people', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview($day, 'Un teléfono.', restErased: true), label: 'Contactos'),
            new FakePersonalDataSource('memberships.member', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview($day, 'Dos fichas.'), label: 'Ficha de socio'),
        );

        $page = $this->searched()->mountAction('erase')->assertMountedActionModalSee('Contactos (menos una parte)');

        $this->view('filament.pages.personal-data.preview', ['preview' => $page->get('preview')])
            ->assertSeeInOrder(['No se toca hasta que alguien lo revise', 'Ficha de socio', 'Dos fichas.', 'Se borra todo menos una parte', 'Contactos', 'Un teléfono.'])
            ->assertDontSee('Ficha de socio (menos una parte)');
    }

    /** Entries written before core#1381 do not say it */
    public function test_older_entries_to_review_are_told_as_before(): void
    {
        PersonalDataRequestModel::query()->create([
            'action' => 'erased',
            'actor_id' => $this->admin->id,
            'kept' => [['source' => 'memberships.member', 'until' => '2033-03-01', 'at_least' => false, 'review' => true]],
            'modules_left_out' => ['inactive' => [], 'uninstalled' => [], 'undeclared' => []],
        ]);

        Livewire::test(PersonalDataPage::class)->assertSee('Ficha de socio (por revisar)');
    }

    /** Before erasing, whoever answers reads what was found and where to sort it out, and what the person is told */
    public function test_the_page_and_the_dialog_give_the_note_for_whoever_answers(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource(
            'contacts.people',
            static fn (): PersonalDataExportDTO => PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Contactos', []), 'Hay <b>tres</b> fichas en Contactos.'),
            static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::parse('2033-03-01'), 'Varias personas.', 'Aclara <b>antes</b> de quién es cada una.'),
            label: 'Contactos',
        ));

        $this->searched()
            ->assertSee('Solo para ti: Hay <b>tres</b> fichas en Contactos.')
            ->assertSee('A la persona se le dice: "Varias personas."')
            ->mountAction('erase')
            ->assertMountedActionModalSee(['Solo para ti: Aclara <b>antes</b> de quién es cada una.', 'Lo que se le dirá a la persona: Varias personas.'])
            ->setActionData(['current_password' => 'secreta-123', 'confirmation' => true])
            ->callMountedAction()
            ->assertSet('reply', static fn (string $reply): bool => ! str_contains($reply, 'Aclara'));
    }

    public function test_without_a_note_for_whoever_answers_nothing_is_said_of_it(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource(
            'contacts.people',
            static fn (): PersonalDataExportDTO => PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Contactos', [])),
            static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::parse('2033-03-01'), 'Varias personas.'),
        ));

        $this->searched()->assertDontSee('Solo para ti')->mountAction('erase')->assertMountedActionModalDontSee('Solo para ti');
    }

    public function test_an_account_with_an_unverified_address_is_warned_about_before_its_address_is_gone(): void
    {
        $user = $this->person(['email_verified_at' => null]);

        Livewire::withQueryParams([PersonalDataPage::ACCOUNT_PARAMETER => (string) $user->id])
            ->test(PersonalDataPage::class)
            ->mountAction('erase')
            ->assertMountedActionModalSee('búscalo antes aparte');
    }

    public function test_erasing_needs_the_box(): void
    {
        $user = $this->person();

        $this->searched()
            ->callAction('erase', ['current_password' => 'secreta-123', 'confirmation' => false])
            ->assertHasActionErrors(['confirmation']);

        $this->assertNull($user->refresh()->deleted_at);
        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    public function test_once_erased_the_page_offers_the_answer_and_forgets_the_person(): void
    {
        $user = $this->person();

        $page = $this->searched()
            ->callAction('erase', ['current_password' => 'secreta-123', 'confirmation' => true])
            ->assertHasNoActionErrors()
            ->assertSet('found', null)
            ->assertNotified('Datos borrados')
            ->assertSee('Respuesta para la persona')
            ->assertSee('La ley obliga a conservar tu ficha.')
            ->assertSee('Agencia Española de Protección de Datos');

        $this->assertStringNotContainsStringIgnoringCase('lucia', (string) json_encode([$page->get('found'), $page->get('preview'), $page->get('reply'), $page->get('data')]));
        $this->assertNotNull($user->refresh()->deleted_at);
        $this->assertDatabaseHas('personal_data_requests', ['user_id' => $user->id, 'action' => 'erased']);
        $page->assertCanSeeTableRecords(PersonalDataRequestModel::query()->get());
    }

    public function test_what_changes_while_the_dialog_is_open_stops_it(): void
    {
        $until = CarbonImmutable::parse('2033-03-01');
        $this->offerPersonalData(new FakePersonalDataSource('memberships.member', erase: static function () use (&$until): PersonalDataErasureDTO {
            return PersonalDataErasureDTO::retainedByLaw($until, 'La ley obliga a conservar tu ficha.');
        }));
        $user = $this->person();
        $page = $this->searched()->mountAction('erase');
        $until = CarbonImmutable::parse('2035-03-01');

        $page->setActionData(['current_password' => 'secreta-123', 'confirmation' => true])
            ->callMountedAction()
            ->assertNotified(__('personal_data.requests.refused.kept_changed'));

        $this->assertNull($user->refresh()->deleted_at);
        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    /** The tab stayed open and the person answered a survey meanwhile */
    public function test_the_dialog_counts_again_what_there_is(): void
    {
        /** @var bool $answered */
        $answered = false;
        $this->offerPersonalData(new FakePersonalDataSource('surveys.answers', static function () use (&$answered): PersonalDataExportDTO {
            return $answered ? new PersonalDataExportDTO(['a' => 1], [new PersonalDataRecordDTO('Respuesta', [])]) : PersonalDataExportDTO::nothing();
        }, label: 'Encuestas'));
        $page = $this->searched()->assertSee('No se ha encontrado nada de esta persona');
        $answered = true;

        $page->mountAction('erase')
            ->assertMountedActionModalSee('Encuestas')
            ->assertMountedActionModalDontSee('No se ha encontrado nada que borrar')
            ->assertSet('found.sources.0.records', 1);
    }

    public function test_the_panel_says_the_same_as_the_answer_when_something_is_pending(): void
    {
        $review = new FakePersonalDataSource(
            'contacts.people',
            static fn (): PersonalDataExportDTO => PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Contactos', [])),
            static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::needsReview(CarbonImmutable::parse('2033-03-01'), 'Varias personas.'),
        );
        $posts = new FakePersonalDataSource('forum.posts', static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 1], [new PersonalDataRecordDTO('Mensaje', [])]));

        foreach (['pending' => [$review], 'partial' => [$review, $posts]] as $progress => $sources) {
            $this->offerPersonalData(...$sources);
            $this->searched()
                ->callAction('erase', ['current_password' => 'secreta-123', 'confirmation' => true])
                ->assertNotified(Notification::make()
                    ->title(__('filament.data_requests.erase.told.'.$progress))
                    ->body(__('filament.data_requests.erase.pending_help'))
                    ->warning()
                    ->persistent());
        }
    }

    public function test_ones_own_account_is_refused_before_the_dialog_opens(): void
    {
        $this->admin->forceFill(['email' => self::ADDRESS, 'email_verified_at' => now()])->save();

        $this->searched()->mountAction('erase')->assertActionNotMounted()
            ->assertNotified(__('personal_data.requests.refused.own_account'));
    }

    /** The browser could send anything: neither the person nor what was shown come from it */
    public function test_the_person_and_the_preview_cannot_be_changed_from_the_browser(): void
    {
        foreach (['found.userId', 'found.searched', 'preview.acceptance', 'reply'] as $property) {
            try {
                $this->searched()->set($property, 'x');
                $this->fail($property.' must be locked.');
            } catch (CannotUpdateLockedPropertyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_log_names_no_address(): void
    {
        $this->searched()->callAction('export', ['current_password' => 'secreta-123', 'tell' => false]);

        Livewire::test(PersonalDataPage::class)
            ->assertSee('Copia descargada')
            ->assertSee('Email sin cuenta (huella')
            ->assertDontSee(self::ADDRESS);
    }

    public function test_looking_people_up_has_a_limit(): void
    {
        foreach (range(1, 20) as $ignored) {
            RateLimiter::hit('personal-data-lookup:'.$this->admin->id);
        }

        $this->searched()->assertSet('found', null);
    }

    /**
     * @return Testable<PersonalDataPage>
     */
    private function searched(string $address = self::ADDRESS): Testable
    {
        return Livewire::test(PersonalDataPage::class)->fillForm(['email' => $address])->call('search');
    }

    private function twoFactorOn(): Mockery\MockInterface
    {
        $twoFactor = Mockery::mock(TwoFactorServiceInterface::class);
        $twoFactor->shouldReceive('isEnabled')->andReturn(true);
        $twoFactor->shouldReceive('enabledAmong')->andReturnUsing(static fn (array $ids): array => $ids);
        $this->app->instance(TwoFactorServiceInterface::class, $twoFactor);

        return $twoFactor;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(array $attributes = []): UserModel
    {
        return UserModel::factory()->create(['name' => 'Lucía Ferrer', 'display_name' => 'Lucía', 'email' => self::ADDRESS, 'email_verified_at' => now(), ...$attributes]);
    }
}
