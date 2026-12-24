<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Users;

use App\Application\AccountDeletion\DTOs\AccountRestorationDTO;
use App\Application\AccountDeletion\Services\AccountRestorationInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountRestorationOutcome;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «Restaurar» on an account that changed since it was read (core#1271): one anonymized meanwhile never comes
 * back, and whoever pressed it is told, also when it happened while the dialog was open.
 */
final class RestoreAccountRaceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $deactivated;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        $this->actingAs(UserModel::factory()->admin()->create());
        $this->deactivated = UserModel::factory()->create();
        $this->deactivated->delete();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function pages(): iterable
    {
        yield 'from the list' => [true];
        yield 'from its page' => [false];
    }

    #[DataProvider('pages')]
    public function test_an_account_anonymized_once_read_stays_deactivated(bool $fromTheList): void
    {
        $dialog = $this->openDialog($fromTheList);
        $this->beforeRestoring($this->anonymize(...));

        $dialog->callMountedAction();

        $this->assertStaysAnonymized($dialog);
    }

    #[DataProvider('pages')]
    public function test_an_account_anonymized_while_the_dialog_was_open_is_told_of(bool $fromTheList): void
    {
        $dialog = $this->openDialog($fromTheList);
        $this->anonymize();

        $dialog->callMountedAction()->assertActionNotMounted();

        $this->assertStaysAnonymized($dialog);
        if (! $fromTheList) {
            // Nothing erased stays on the screen
            $dialog->assertRedirect(UserResource::getUrl('edit', ['record' => $this->deactivated]));
        }
    }

    #[DataProvider('pages')]
    public function test_an_account_that_changed_before_the_button_was_pressed_is_told_of(bool $fromTheList): void
    {
        $page = $this->page($fromTheList);
        $this->anonymize();

        $this->pressRestore($page, $fromTheList)->assertActionNotMounted();

        $this->assertStaysAnonymized($page);
        if (! $fromTheList) {
            // The page still showed the name that was erased
            $page->assertRedirect(UserResource::getUrl('edit', ['record' => $this->deactivated]));
        }
    }

    #[DataProvider('pages')]
    public function test_one_restored_before_the_button_was_pressed_is_no_error(bool $fromTheList): void
    {
        $page = $this->page($fromTheList);
        $this->restoreElsewhere();

        $this->pressRestore($page, $fromTheList)->assertActionNotMounted()->assertNotified('Esta cuenta ya estaba activa');
    }

    #[DataProvider('pages')]
    public function test_whoever_may_not_restore_accounts_is_told_nothing(bool $fromTheList): void
    {
        $role = RoleModel::query()->create(['name' => 'reader', 'display_name' => 'Lectura']);
        foreach (['view_any', 'view', 'update'] as $action) {
            $role->permissions()->attach(PermissionModel::query()->firstOrCreate(['key' => 'users.'.$action], ['label' => $action, 'resource' => 'users', 'action' => $action]));
        }
        $reader = UserModel::factory()->create();
        $reader->roles()->attach($role);
        $this->actingAs($reader);
        $page = $this->page($fromTheList);
        $this->anonymize();

        $this->pressRestore($page, $fromTheList)->assertActionNotMounted()->assertNotNotified()->assertNoRedirect();
    }

    public function test_it_is_told_too_when_the_filters_no_longer_find_the_account(): void
    {
        $dialog = $this->openDialog(true, onlyDeactivated: true);
        $this->restoreElsewhere();

        $dialog->callMountedAction()->assertActionNotMounted()->assertNotified('Esta cuenta ya estaba activa');
    }

    #[DataProvider('pages')]
    public function test_an_account_somebody_else_restored_is_no_error(bool $fromTheList): void
    {
        foreach ([$this->restoreElsewhere(...), fn () => $this->beforeRestoring($this->restoreElsewhere(...))] as $meanwhile) {
            UserModel::query()->find($this->deactivated->id)?->delete();
            $dialog = $this->openDialog($fromTheList);
            $meanwhile();

            $dialog->callMountedAction()
                ->assertNotified('Esta cuenta ya estaba activa')
                ->assertNotNotified('Usuario restaurado');

            $this->assertNotSoftDeleted($this->deactivated);
        }
    }

    #[DataProvider('pages')]
    public function test_a_deactivated_account_comes_back(bool $fromTheList): void
    {
        $dialog = $this->openDialog($fromTheList)->callMountedAction()->assertNotified('Usuario restaurado')->assertActionNotMounted();

        $this->assertNotSoftDeleted($this->deactivated);
        if (! $fromTheList) {
            $dialog->assertActionHidden(RestoreAction::class)->assertActionVisible('deactivate');
        }
    }

    #[DataProvider('pages')]
    public function test_only_looking_while_impersonating_restores_nothing(bool $fromTheList): void
    {
        $viewed = UserModel::factory()->admin()->create(['display_name' => 'Marta']);
        $this->actingAs($viewed);
        $this->app->make(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $viewed, ImpersonationMode::ReadOnly, 'log-id');

        $this->openDialog($fromTheList)
            ->callMountedAction()
            ->assertNotified(__('filament.impersonation_read_only.refused', ['name' => 'Marta']))
            ->assertNotNotified('Usuario restaurado');

        $this->assertSoftDeleted($this->deactivated);
    }

    /**
     * @return Testable<ListUsers>|Testable<EditUser>
     */
    private function openDialog(bool $fromTheList, bool $onlyDeactivated = false): Testable
    {
        if (! $fromTheList) {
            return Livewire::test(EditUser::class, ['record' => $this->deactivated->getRouteKey()])->mountAction(RestoreAction::class);
        }

        $list = Livewire::test(ListUsers::class);
        if ($onlyDeactivated) {
            $list->filterTable('trashed', false);
        }

        return $list->mountAction(TestAction::make(RestoreAction::class)->table($this->deactivated));
    }

    /**
     * @return Testable<ListUsers>|Testable<EditUser>
     */
    private function page(bool $fromTheList): Testable
    {
        return $fromTheList ? Livewire::test(ListUsers::class) : Livewire::test(EditUser::class, ['record' => $this->deactivated->getRouteKey()]);
    }

    /**
     * As the browser does with a page drawn before: the button is still there.
     *
     * @param  Testable<ListUsers>|Testable<EditUser>  $page
     * @return Testable<ListUsers>|Testable<EditUser>
     */
    private function pressRestore(Testable $page, bool $fromTheList): Testable
    {
        return $page->call('mountAction', 'restore', [], $fromTheList ? ['table' => true, 'recordKey' => (string) $this->deactivated->id] : []);
    }

    /** After Filament read the account and let the action run, before the service takes its row */
    private function beforeRestoring(Closure $then): void
    {
        $service = $this->app->make(AccountRestorationInterface::class);
        $this->app->instance(AccountRestorationInterface::class, new readonly class($service, $then) implements AccountRestorationInterface
        {
            public function __construct(private AccountRestorationInterface $service, private Closure $then) {}

            public function restore(string $userId): AccountRestorationDTO
            {
                ($this->then)();

                return $this->service->restore($userId);
            }

            public function obstacle(string $userId): ?AccountRestorationOutcome
            {
                return $this->service->obstacle($userId);
            }
        });
    }

    private function anonymize(): void
    {
        $this->app->make(UserServiceInterface::class)->anonymize((string) $this->deactivated->id);
    }

    private function restoreElsewhere(): void
    {
        UserModel::query()->withTrashed()->findOrFail($this->deactivated->id)->restore();
    }

    /**
     * @param  Testable<ListUsers>|Testable<EditUser>  $dialog
     */
    private function assertStaysAnonymized(Testable $dialog): void
    {
        $account = UserModel::query()->withTrashed()->findOrFail($this->deactivated->id);
        $this->assertNotNull($account->anonymized_at);
        $this->assertTrue($account->trashed(), 'An anonymized account must never be active again.');
        $dialog->assertNotified('No se ha restaurado la cuenta')->assertNotNotified('Usuario restaurado');
    }
}
