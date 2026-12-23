<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Users;

use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/** The panel tells an account on its way out (core#1057) from one the administration deactivated */
final class PendingAccountDeletionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $leaving;

    private UserModel $deactivated;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        Notification::fake();
        // The migrations first, under the real clock: some stamp the time, which later test classes compare with now
        DB::table('users')->exists();
        Carbon::setTestNow('2026-12-22 10:00:00');
        $this->actingAs(UserModel::factory()->admin()->create());
        $this->leaving = UserModel::factory()->create();
        $this->deactivated = UserModel::factory()->create();
        $this->deactivated->delete();
        $this->app->make(AccountDeletionInterface::class)->request((string) $this->leaving->id, AccountDeletionReason::OwnRequest);
        $this->leaving->refresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_list_says_so(): void
    {
        Livewire::test(ListUsers::class)
            ->filterTable('trashed', true)
            ->assertTableColumnStateSet('status', 'Baja pedida', $this->leaving)
            ->assertTableColumnStateSet('status', 'Desactivado', $this->deactivated)
            ->assertSee('ha pedido la baja: sus datos se borrar');
    }

    public function test_the_page_of_the_account_says_until_when(): void
    {
        Livewire::test(EditUser::class, ['record' => $this->leaving->getRouteKey()])->assertSee('La persona ha pedido la baja');
        Livewire::test(EditUser::class, ['record' => $this->deactivated->getRouteKey()])->assertDontSee('ha pedido la baja');
    }

    public function test_restoring_it_cancels_the_deletion(): void
    {
        Livewire::test(ListUsers::class)
            ->filterTable('trashed', true)
            ->mountAction(TestAction::make('restore')->table($this->leaving))
            ->assertMountedActionModalSee('Al restaurarla se cancela la baja')
            ->callMountedAction();

        $this->assertNotSoftDeleted($this->leaving);
        $this->assertDatabaseCount('account_deletions', 0);
    }
}
