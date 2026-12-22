<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Users;

use App\Application\Services\UserServiceInterface;
use App\Domain\Events\UserProfileUpdated;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Support\Exceptions\Halt;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Anonymizing an account erases the person for good (core#1099): a form opened before it still
 * holds their data and must not write it back. The page itself stays readable, for its history.
 */
final class AnonymizedAccountFormTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
        Notification::fake();
    }

    public function test_a_form_opened_before_anonymizing_saves_nothing(): void
    {
        $user = $this->deactivatedAccount();
        $page = Livewire::test(EditUser::class, ['record' => $user->getRouteKey()]);
        $row = $this->anonymize($user);
        Event::fake([UserProfileUpdated::class]);

        $page->fillForm(['name' => 'Ana García', 'display_name' => 'Ana', 'email' => 'other@example.com'])
            ->call('save')
            ->assertNotified(__('filament.users.notifications.anonymizedNotSaved'))
            ->assertDontSee('Ana García')
            ->assertDontSee('other@example.com');

        $this->assertNotSame('Ana García', $page->get('data.name'));
        $this->assertNotSame('other@example.com', $page->get('data.email'));
        $this->assertEquals($row, $this->row($user));
        Notification::assertNothingSent();
        Event::assertNotDispatched(UserProfileUpdated::class);
    }

    public function test_a_picture_chosen_in_that_form_is_not_stored(): void
    {
        Storage::fake('images');
        $user = $this->deactivatedAccount();
        $page = Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['avatar_public_id' => UploadedFile::fake()->image('ana.jpg')]);
        $this->anonymize($user);

        $page->call('save');

        $this->assertSame([], Storage::disk('images')->allFiles());
    }

    public function test_an_account_anonymized_while_the_save_is_running_keeps_nothing(): void
    {
        $user = $this->deactivatedAccount();
        $page = Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])->instance();
        $this->assertInstanceOf(EditUser::class, $page);
        // Read before anonymizing, as in a save that had already started
        $stale = UserModel::withTrashed()->findOrFail($user->id);
        $row = $this->anonymize($user);

        try {
            (fn (): mixed => $this->handleRecordUpdate($stale, ['name' => 'Ana García', 'email' => 'other@example.com']))->call($page);
            $this->fail('The save was not refused');
        } catch (Halt) {
            $this->assertEquals($row, $this->row($user));
        }

        Notification::assertNothingSent();
    }

    public function test_the_page_of_an_anonymized_account_opens_without_a_save_button(): void
    {
        $user = $this->deactivatedAccount();
        $this->anonymize($user);
        $save = __('filament-panels::resources/pages/edit-record.form.actions.save.label');

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->assertOk()
            ->assertFormFieldDisabled('name')
            ->assertDontSee($save);
        Livewire::test(EditUser::class, ['record' => $this->deactivatedAccount()->getRouteKey()])
            ->assertFormFieldEnabled('name')
            ->assertSee($save);
    }

    public function test_a_deactivated_account_can_still_be_saved(): void
    {
        $user = $this->deactivatedAccount();

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->fillForm(['display_name' => 'Ana'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Ana', UserModel::withTrashed()->find($user->id)?->display_name);
    }

    private function deactivatedAccount(): UserModel
    {
        $user = UserModel::factory()->create();
        $user->delete();

        return $user;
    }

    private function anonymize(UserModel $user): object
    {
        app(UserServiceInterface::class)->anonymize($user->id);
        $row = $this->row($user);
        $this->assertNotNull($row);
        $this->assertNotNull(UserModel::withTrashed()->find($user->id)?->anonymized_at);

        return $row;
    }

    private function row(UserModel $user): ?object
    {
        return DB::table('users')->where('id', $user->id)->first();
    }
}
