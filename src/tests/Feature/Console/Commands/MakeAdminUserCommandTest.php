<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The first administrator of an installation, created from the console when there may be no mail yet.
 */
final class MakeAdminUserCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string NAME = 'What is the username?';

    private const string EMAIL = 'What is the email address?';

    private const string PASSWORD = 'What is the password?';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin' => 'Administración', 'member' => 'Miembro'] as $name => $label) {
            RoleModel::query()->firstOrCreate(['name' => $name], ['display_name' => $label]);
        }
        Notification::fake();
    }

    public function test_the_account_is_verified_and_administers_the_site(): void
    {
        $this->artisanCommand('make:admin-user')
            ->expectsQuestion(self::NAME, 'presidencia')
            ->expectsQuestion(self::EMAIL, 'admin@example.com')
            ->expectsQuestion(self::PASSWORD, 'a-long-password')
            ->expectsOutputToContain('created successfully')
            ->assertSuccessful();

        $user = UserModel::query()->where('email', 'admin@example.com')->firstOrFail();
        $this->assertSame('presidencia', $user->name);
        // Never the account name: whoever signs in chooses the public one (core#1341)
        $this->assertNull($user->display_name);
        $this->actingAs($user)->get(route('profile.show'))->assertRedirect(route('public-name.show'));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue(Hash::check('a-long-password', $user->password));
        $this->assertEqualsCanonicalizing(['admin', 'member'], $user->roles()->pluck('name')->all());
        $this->assertTrue($this->app->make(AuthorizationServiceInterface::class)->can($user, 'admin.access'));
        // Verified already: there is no link to follow
        Notification::assertNothingSent();
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function refusedAnswers(): array
    {
        return [
            'a username in use' => [[self::NAME => 'taken'], 'A user with this username already exists.'],
            'something that is no address' => [[self::NAME => 'presidencia', self::EMAIL => 'no address'], 'Please enter a valid email address.'],
            'an address in use' => [[self::NAME => 'presidencia', self::EMAIL => 'taken@example.com'], 'A user with this email already exists.'],
            'a short password' => [[self::NAME => 'presidencia', self::EMAIL => 'admin@example.com', self::PASSWORD => 'short'], 'The password must be at least 8 characters.'],
        ];
    }

    /**
     * On a terminal the question is asked again; without one, as here, the command ends.
     *
     * @param  array<string, string>  $answers
     */
    #[DataProvider('refusedAnswers')]
    public function test_an_answer_that_is_not_valid_creates_nothing(array $answers, string $message): void
    {
        UserModel::factory()->create(['name' => 'taken', 'email' => 'taken@example.com']);
        $command = $this->artisanCommand('make:admin-user');

        foreach ($answers as $question => $answer) {
            $command->expectsQuestion($question, $answer);
        }

        $command->expectsOutputToContain($message)->assertFailed()->run();

        $this->assertSame(1, UserModel::query()->count());
    }
}
