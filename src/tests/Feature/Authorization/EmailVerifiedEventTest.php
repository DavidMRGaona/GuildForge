<?php

declare(strict_types=1);

namespace Tests\Feature\Authorization;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Domain\Events\UserEmailVerified;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use ArrayObject;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Modules hear that the address of an account has just been verified, however it happened: once,
 * after the commit, and never for an address that already was.
 */
final class EmailVerifiedEventTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_following_the_link_sent_on_registering_dispatches_it_once(): void
    {
        $user = UserModel::factory()->unverified()->create();
        $this->actingAs($user);
        Event::fake([UserEmailVerified::class]);

        $this->get($this->verificationLink($user))->assertSessionHas('success');
        // Followed again, the address already was verified
        $this->get($this->verificationLink($user))->assertSessionHas('success');

        $this->assertDispatchedOnceFor($user);
    }

    public function test_a_link_that_verifies_nothing_dispatches_nothing(): void
    {
        $user = UserModel::factory()->unverified()->create();
        $this->actingAs($user);
        Event::fake([UserEmailVerified::class]);

        $this->get($this->verificationLink($user, 'another@example.com'))->assertSessionHas('error');

        Event::assertNotDispatched(UserEmailVerified::class);
    }

    public function test_confirming_a_new_address_dispatches_it_for_an_unverified_account(): void
    {
        $user = UserModel::factory()->unverified()->create(['pending_email' => 'New@example.com']);
        $this->actingAs($user);
        Event::fake([UserEmailVerified::class]);

        $this->get($this->pendingEmailLink($user))->assertSessionHas('success');

        $this->assertDispatchedOnceFor($user);
    }

    public function test_confirming_a_new_address_dispatches_it_for_a_verified_account(): void
    {
        // The account was verified, but not at the address it has now
        $user = UserModel::factory()->create(['pending_email' => 'New@example.com']);
        $this->actingAs($user);
        Event::fake([UserEmailVerified::class]);

        $this->get($this->pendingEmailLink($user))->assertSessionHas('success');

        $this->assertDispatchedOnceFor($user);
    }

    public function test_creating_an_account_marked_as_verified_dispatches_it(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Event::fake([UserEmailVerified::class]);

        $this->createFromThePanel(markVerified: true);

        $this->assertDispatchedOnceFor(UserModel::query()->where('email', 'created@example.com')->firstOrFail());
    }

    public function test_creating_an_account_without_the_mark_dispatches_nothing(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        Event::fake([UserEmailVerified::class]);

        $this->createFromThePanel(markVerified: false);

        Event::assertNotDispatched(UserEmailVerified::class);
    }

    public function test_other_changes_of_a_verified_account_dispatch_nothing(): void
    {
        $user = UserModel::factory()->create();
        Event::fake([UserEmailVerified::class]);

        $user->update(['display_name' => 'Another name']);
        // Asking for a new address and withdrawing it verify nothing
        $user->update(['pending_email' => 'new@example.com']);
        $user->update(['pending_email' => null]);

        Event::assertNotDispatched(UserEmailVerified::class);
    }

    public function test_it_waits_for_the_commit_and_a_rollback_dispatches_nothing(): void
    {
        $user = UserModel::factory()->unverified()->create();
        /** @var ArrayObject<int, string> $dispatched */
        $dispatched = new ArrayObject;
        Event::listen(UserEmailVerified::class, static function (UserEmailVerified $event) use ($dispatched): void {
            $dispatched->append($event->userId);
        });

        try {
            DB::transaction(static function () use ($user): void {
                UserModel::query()->findOrFail($user->id)->markEmailAsVerified();

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $dispatched->getArrayCopy());

        DB::transaction(function () use ($user, $dispatched): void {
            UserModel::query()->findOrFail($user->id)->markEmailAsVerified();

            $this->assertSame([], $dispatched->getArrayCopy());
        });

        $this->assertSame([$user->id], $dispatched->getArrayCopy());
    }

    /**
     * @return array<string, array{ImpersonationMode}>
     */
    public static function modes(): array
    {
        return [
            'read only' => [ImpersonationMode::ReadOnly],
            'simulate' => [ImpersonationMode::Simulate],
        ];
    }

    #[DataProvider('modes')]
    public function test_nothing_is_dispatched_while_impersonating(ImpersonationMode $mode): void
    {
        $admin = UserModel::factory()->admin()->create();
        $user = UserModel::factory()->unverified()->create();
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $user, $mode);
        Event::fake([UserEmailVerified::class]);

        $this->get($this->verificationLink($user))->assertSessionHas('success');

        Event::assertNotDispatched(UserEmailVerified::class);
        $this->assertNull(UserModel::query()->findOrFail($user->id)->email_verified_at);
    }

    private function assertDispatchedOnceFor(UserModel $user): void
    {
        Event::assertDispatchedTimes(UserEmailVerified::class, 1);
        Event::assertDispatched(
            UserEmailVerified::class,
            static fn (UserEmailVerified $event): bool => $event->userId === $user->id,
        );
    }

    private function verificationLink(UserModel $user, ?string $address = null): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($address ?? $user->email),
        ]);
    }

    private function pendingEmailLink(UserModel $user): string
    {
        return URL::temporarySignedRoute('verification.pending-email', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1((string) $user->pending_email),
        ]);
    }

    private function createFromThePanel(bool $markVerified): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'created',
                'email' => 'created@example.com',
                'password' => 'a-long-password',
                'mark_email_verified' => $markVerified,
            ])
            ->call('create')
            ->assertHasNoFormErrors();
    }
}
