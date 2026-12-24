<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Users;

use App\Filament\Actions\AnonymizeAccountAction;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Database\ActsOnceAnAccountIsHeld;
use Tests\TestCase;

/** «Anonimizar» is for deactivated accounts: one restored just before it is confirmed keeps its data (core#1271) */
final class AnonymizeRestoredAccountTest extends TestCase
{
    use ActsOnceAnAccountIsHeld;
    use LazilyRefreshDatabase;

    /**
     * @return iterable<string, array{bool}>
     */
    public static function pages(): iterable
    {
        yield 'from the list' => [true];
        yield 'from its page' => [false];
    }

    #[DataProvider('pages')]
    public function test_an_account_restored_meanwhile_is_not_anonymized(bool $fromTheList): void
    {
        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        $this->actingAs(UserModel::factory()->admin()->create());
        $user = UserModel::factory()->create(['name' => 'ana']);
        $user->delete();
        $page = $fromTheList
            ? Livewire::test(ListUsers::class)->mountAction(TestAction::make(AnonymizeAccountAction::NAME)->table($user))
            : Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->mountAction(AnonymizeAccountAction::NAME);
        $page->fillForm(['confirmation' => true]);
        $this->onceAnAccountIsHeld(static fn () => UserModel::query()->withTrashed()->findOrFail($user->id)->restore());

        $page->callMountedAction()->assertNotified(__('personal_data.requests.refused.not_deactivated'));

        // On one connection the refusal undoes the other person's change too, so only the data is looked at
        $user->refresh();
        $this->assertSame(['ana', null], [$user->name, $user->anonymized_at]);
        $this->assertDatabaseCount('personal_data_requests', 0);
    }
}
