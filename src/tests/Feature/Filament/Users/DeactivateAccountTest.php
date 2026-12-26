<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Users;

use App\Application\Services\SettingsServiceInterface;
use App\Filament\Actions\DeactivateAccountAction;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeactivationReasonModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Moderation\ReadsDecisionNotices;
use Tests\TestCase;

/** «Desactivar» asks whether its owner is told (core#1317), from the list and from the user page alike */
final class DeactivateAccountTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ReadsDecisionNotices;

    private UserModel $person;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        $this->actingAs(UserModel::factory()->admin()->create());
        $this->person = UserModel::factory()->create();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function places(): iterable
    {
        yield 'the list' => [false];
        yield 'the user page' => [true];
    }

    #[DataProvider('places')]
    public function test_nothing_is_chosen_beforehand(bool $onPage): void
    {
        $this->deactivate($onPage, [])->assertHasFormErrors(['notice']);

        $this->assertFalse($this->person->refresh()->trashed());
    }

    #[DataProvider('places')]
    public function test_telling_the_person_needs_a_reason(bool $onPage): void
    {
        $this->deactivate($onPage, ['notice' => DeactivateAccountAction::TELL, 'reason' => ''])->assertHasFormErrors(['reason']);
        $this->deactivate($onPage, ['notice' => DeactivateAccountAction::TELL, 'reason' => "\u{200B}"])->assertHasFormErrors(['reason']);

        $this->assertFalse($this->person->refresh()->trashed());
        $this->assertSame([], $this->mailsTo($this->person));
    }

    #[DataProvider('places')]
    public function test_the_person_told_is_mailed_the_reason(bool $onPage): void
    {
        $this->deactivate($onPage, ['notice' => DeactivateAccountAction::TELL, 'reason' => 'Has enviado spam.'])
            ->assertHasNoFormErrors()
            ->assertNotified(__('filament.users.actions.deactivated'));

        $this->assertTrue($this->person->refresh()->trashed());
        $this->assertStringContainsString('Motivo: Has enviado spam.', $this->mailsTo($this->person)[0]['text']);
    }

    #[DataProvider('places')]
    public function test_a_person_not_told_is_deactivated_all_the_same(bool $onPage): void
    {
        // A reason forged along with it is not kept either
        $this->deactivate($onPage, ['notice' => DeactivateAccountAction::SILENT, 'reason' => 'No debería guardarse'])->assertHasNoFormErrors();

        $this->assertTrue($this->person->refresh()->trashed());
        $this->assertSame([], $this->mailsTo($this->person));
        $this->assertSame(0, AccountDeactivationReasonModel::query()->count());
    }

    #[DataProvider('places')]
    public function test_one_deactivated_while_the_dialog_was_open_is_said_to_be_so(bool $onPage): void
    {
        $dialog = $onPage
            ? Livewire::test(EditUser::class, ['record' => $this->person->id])->mountAction('deactivate')
            : Livewire::test(ListUsers::class)->mountAction(TestAction::make('deactivate')->table($this->person));
        $dialog->fillForm(['notice' => DeactivateAccountAction::TELL])->fillForm(['reason' => 'Has enviado spam.']);
        UserModel::query()->findOrFail($this->person->id)->delete();

        $dialog->callMountedAction()->assertNotified(__('filament.users.actions.deactivateModal.already'));

        $this->assertSame([], $this->mailsTo($this->person));
        $this->assertSame(0, AccountDeactivationReasonModel::query()->count());
    }

    #[DataProvider('places')]
    public function test_a_deactivated_account_is_not_offered_to_be_deactivated(bool $onPage): void
    {
        $this->person->delete();

        $onPage
            ? Livewire::test(EditUser::class, ['record' => $this->person->id])->assertActionHidden('deactivate')
            : Livewire::test(ListUsers::class)->assertActionHidden(TestAction::make('deactivate')->table($this->person));
    }

    public function test_a_choice_that_is_not_offered_is_refused(): void
    {
        $this->deactivate(false, ['notice' => 'whatever'])->assertHasFormErrors(['notice']);

        $this->assertFalse($this->person->refresh()->trashed());
    }

    public function test_a_usual_reason_fills_the_text_and_never_loses_what_was_written(): void
    {
        $usual = __('moderation.usual_reasons.account.spam');
        $other = __('moderation.usual_reasons.account.rules');

        Livewire::test(ListUsers::class)
            ->mountAction(TestAction::make('deactivate')->table($this->person))
            ->fillForm(['notice' => DeactivateAccountAction::TELL])
            ->fillForm(['usual_reason' => $other])
            ->assertSchemaStateSet(['reason' => $other])
            ->fillForm(['usual_reason' => $usual])
            ->assertSchemaStateSet(['reason' => $usual])
            ->fillForm(['reason' => 'Ha pasado tres veces.'])
            ->fillForm(['usual_reason' => $other])
            ->assertSchemaStateSet(['reason' => $other.' Ha pasado tres veces.']);
    }

    public function test_whoever_deactivates_is_warned_when_the_mail_cannot_leave(): void
    {
        app(SettingsServiceInterface::class)->set('mail_enabled', '0');

        $this->deactivate(false, ['notice' => DeactivateAccountAction::TELL, 'reason' => 'Has enviado spam.'])
            ->assertNotified(__('filament.users.actions.deactivateModal.notTold'));

        $this->assertTrue($this->person->refresh()->trashed());
    }

    public function test_the_page_of_a_deactivated_account_says_the_reason_its_owner_was_given(): void
    {
        $this->deactivate(false, ['notice' => DeactivateAccountAction::TELL, 'reason' => 'Has enviado <b>spam</b>.']);

        $this->get(UserResource::getUrl('edit', ['record' => $this->person]))
            ->assertOk()
            ->assertSee('Motivo que se escribió para la persona: Has enviado <b>spam</b>.');
    }

    public function test_an_anonymized_account_in_use_is_deactivated_without_asking(): void
    {
        $this->person->forceFill(['anonymized_at' => now()])->save();

        $this->deactivate(false, [])->assertHasNoFormErrors();

        $this->assertTrue($this->person->refresh()->trashed());
        $this->assertSame([], $this->mailsTo($this->person));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Testable<ListUsers|EditUser>
     */
    private function deactivate(bool $onPage, array $data): Testable
    {
        return $onPage
            ? Livewire::test(EditUser::class, ['record' => $this->person->id])->callAction('deactivate', $data)
            : Livewire::test(ListUsers::class)->callAction(TestAction::make('deactivate')->table($this->person), $data);
    }
}
