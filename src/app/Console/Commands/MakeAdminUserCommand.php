<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Authorization\Services\MemberRoleServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

final class MakeAdminUserCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'make:admin-user';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a new admin user for Filament';

    /**
     * Execute the console command.
     */
    public function handle(AuthorizationServiceInterface $authorization, MemberRoleServiceInterface $memberRole): int
    {
        $name = text(
            label: 'What is the username?',
            required: true,
            validate: fn (string $value) => UserModel::where('name', $value)->exists()
                ? 'A user with this username already exists.'
                : null
        );

        $email = text(
            label: 'What is the email address?',
            required: true,
            validate: function (string $value) {
                if (! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    return 'Please enter a valid email address.';
                }
                if (UserModel::where('email', $value)->exists()) {
                    return 'A user with this email already exists.';
                }

                return null;
            }
        );

        $password = password(
            label: 'What is the password?',
            required: true,
            validate: fn (string $value) => strlen($value) < 8
                ? 'The password must be at least 8 characters.'
                : null
        );

        // No public name: the account name is only for the team, so the person chooses it on entering the site
        $user = new UserModel([
            'id' => Str::uuid()->toString(),
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
        ]);
        // Whoever runs this vouches for the address, and a new installation may have no mail to send a link
        // with. Not mass assignable on purpose, like markEmailAsVerified(): create() would drop it (core#1187)
        $user->forceFill(['email_verified_at' => $user->freshTimestamp()])->save();

        // Attach admin role if it exists
        if (RoleModel::where('name', 'admin')->exists()) {
            $authorization->assignRole($user, 'admin');
        }

        $memberRole->assignTo($user);

        $this->components->info("Admin user [{$email}] created successfully.");

        return self::SUCCESS;
    }
}
