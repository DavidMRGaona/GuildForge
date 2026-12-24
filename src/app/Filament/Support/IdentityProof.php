<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Application\TwoFactor\Services\SecondFactorProof;
use App\Domain\TwoFactor\Exceptions\TwoFactorException;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\TextInput;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * Whoever holds an open panel session proving who they are before taking somebody's data out or erasing it
 * (core#1059): the password and, with two-factor authentication on, a code, for the dialog of an action.
 * Attempts count with those of the account settings, on the limit `two-factor-manage`, so asking here
 * gives nobody extra tries at a password or a code.
 */
final readonly class IdentityProof
{
    public const string PASSWORD = 'current_password';

    public const string CODE = 'code';

    private const string LIMITER = 'two-factor-manage';

    public function __construct(
        private SecondFactorProof $secondFactor,
    ) {}

    /**
     * @return list<TextInput>
     *
     * @throws TwoFactorException when it cannot be told whether a code is needed: never taken as «off»
     */
    public function fields(): array
    {
        $password = TextInput::make(self::PASSWORD)
            ->label(__('filament.identity_proof.password'))
            ->helperText(__('filament.identity_proof.password_help'))
            ->password()
            ->revealable()
            ->autocomplete('current-password')
            ->maxLength(255)
            ->required();

        return $this->secondFactor->isRequired((string) $this->account()->id)
            ? [$password, TextInput::make(self::CODE)
                ->label(__('filament.identity_proof.code'))
                ->helperText(__('filament.identity_proof.code_help'))
                ->autocomplete('one-time-code')
                ->maxLength(32)
                ->required()]
            : [$password];
    }

    /**
     * The password first, so a wrong one never uses up a code.
     *
     * @param  array<string, mixed>  $data  of the dialog
     *
     * @throws ValidationException on the field that is wrong
     * @throws TwoFactorException
     */
    public function assert(#[\SensitiveParameter] array $data, Component&HasActions $livewire): void
    {
        $account = $this->account();
        $password = $data[self::PASSWORD] ?? null;
        $code = $data[self::CODE] ?? null;

        $this->countAttempt($livewire);

        if (! is_string($password) || ! Hash::check($password, $account->getAuthPassword())) {
            $this->refuse($livewire, self::PASSWORD, __('validation.current_password'));
        }

        if ($this->secondFactor->isRequired((string) $account->id)
            && (! is_string($code) || trim($code) === '' || ! $this->secondFactor->accepts((string) $account->id, trim($code)))) {
            $this->refuse($livewire, self::CODE, __('two_factor.profile.invalid_code'));
        }
    }

    /**
     * The very counters of the routes with `throttle:two-factor-manage`.
     */
    private function countAttempt(Component&HasActions $livewire): void
    {
        $limiter = RateLimiter::limiter(self::LIMITER);
        /** @var list<Limit> $limits */
        $limits = $limiter === null ? [] : array_values((array) $limiter(request()));

        // Without its limit no password may be tried at all
        if ($limits === []) {
            $this->refuse($livewire, self::PASSWORD, __('filament.identity_proof.unavailable'));
        }

        foreach ($limits as $limit) {
            $key = md5(self::LIMITER.$limit->key);

            if (RateLimiter::tooManyAttempts($key, $limit->maxAttempts)) {
                $this->refuse($livewire, self::PASSWORD, __('personal_data.requests.refused.too_many_attempts', ['seconds' => RateLimiter::availableIn($key)]));
            }
        }

        foreach ($limits as $limit) {
            RateLimiter::hit(md5(self::LIMITER.$limit->key), $limit->decaySeconds);
        }
    }

    private function refuse(Component&HasActions $livewire, string $field, string $message): never
    {
        throw ValidationException::withMessages([
            'mountedActions.'.array_key_last($livewire->mountedActions ?? [0]).'.data.'.$field => $message,
        ]);
    }

    private function account(): UserModel
    {
        $account = Auth::user();

        return $account instanceof UserModel ? $account : abort(403);
    }
}
