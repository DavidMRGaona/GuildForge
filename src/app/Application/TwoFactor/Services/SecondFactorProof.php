<?php

declare(strict_types=1);

namespace App\Application\TwoFactor\Services;

use App\Domain\TwoFactor\Exceptions\TwoFactorException;
use App\Domain\TwoFactor\ValueObjects\TotpCode;

/**
 * Whoever holds a signed-in session proving the account's second factor again before something
 * sensitive (changing it, asking for a copy of the account's data): a code from the app or a
 * recovery code, which is used up. Ask for the password first, so a wrong one never uses up a
 * code, and keep the attempt limit on the route (`throttle:two-factor-manage`, one per account for
 * every route that takes a code, so another route gives no extra attempts).
 */
final readonly class SecondFactorProof
{
    public function __construct(
        private TwoFactorServiceInterface $twoFactor,
    ) {}

    /**
     * Whether the account has two-factor authentication on, so a code must be asked for.
     *
     * @throws TwoFactorException when it cannot be read: never taken as «off»
     */
    public function isRequired(string $userId): bool
    {
        return $this->twoFactor->isEnabled($userId);
    }

    /**
     * False for a wrong or already used code, never telling which of the two kinds it was.
     *
     * @throws TwoFactorException
     */
    public function accepts(string $userId, #[\SensitiveParameter] string $code): bool
    {
        return TotpCode::tryFrom($code) instanceof TotpCode
            ? $this->twoFactor->verify($userId, $code)
            : $this->twoFactor->useRecoveryCode($userId, $code);
    }
}
