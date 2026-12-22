<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Users;

use App\Application\Services\UserServiceInterface;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * An anonymized account is nobody any more and never comes back (core#1111): neither the list nor
 * the policy lets anybody restore it.
 */
final class RestoreAnonymizedAccountTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = UserModel::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    public function test_the_list_offers_no_restore_for_an_anonymized_account(): void
    {
        $this->assertFalse($this->isOffered($this->anonymizedAccount()));
        $this->assertTrue($this->isOffered($this->deactivatedAccount()));
    }

    public function test_the_policy_refuses_it_even_to_an_administrator(): void
    {
        $this->assertFalse(Gate::forUser($this->admin)->allows('restore', $this->anonymizedAccount()));
        $this->assertTrue(Gate::forUser($this->admin)->allows('restore', $this->deactivatedAccount()));
    }

    public function test_a_deactivated_account_is_still_restored_from_the_list(): void
    {
        $user = $this->deactivatedAccount();

        Livewire::test(ListUsers::class)
            ->filterTable('trashed', true)
            ->callAction(TestAction::make(RestoreAction::class)->table($user))
            ->assertHasNoActionErrors();

        $this->assertNotNull(UserModel::query()->find($user->id));
    }

    private function isOffered(UserModel $user): bool
    {
        $list = Livewire::test(ListUsers::class)->filterTable('trashed', true)->instance();
        $this->assertInstanceOf(ListUsers::class, $list);

        // The row's own copy of the record: Filament remembers the visibility of a grouped action by object
        return $list->getTable()->getAction('restore')?->record($user)->isVisible() ?? false;
    }

    private function deactivatedAccount(): UserModel
    {
        $user = UserModel::factory()->create();
        $user->delete();

        return $user;
    }

    private function anonymizedAccount(): UserModel
    {
        $user = $this->deactivatedAccount();
        app(UserServiceInterface::class)->anonymize($user->id);

        return UserModel::withTrashed()->findOrFail($user->id);
    }
}
