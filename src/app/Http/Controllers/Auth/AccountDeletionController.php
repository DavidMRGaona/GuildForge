<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Application\AccountDeletion\DTOs\AccountDeletionPreviewDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\TwoFactor\Services\SecondFactorProof;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\AccountDeletion\Enums\AccountDeletionRefusal;
use App\Domain\AccountDeletion\Exceptions\AccountDeletionRefusedException;
use App\Domain\TwoFactor\Exceptions\TwoFactorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\DeleteAccountRequest;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\ModuleLabels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

/**
 * «Darme de baja» in «Ajustes de la cuenta → Seguridad» (core#1057). What it means is asked for when
 * the dialog opens; asking for it needs the password, the box and, with two-factor authentication on,
 * a code, in that order. The account then leaves this session like every other one.
 */
final class AccountDeletionController extends Controller
{
    /** About the person, and different on every request */
    private const array NO_STORE = ['Cache-Control' => 'no-store, private'];

    public function __construct(
        private readonly AccountDeletionInterface $deletions,
        private readonly SecondFactorProof $secondFactor,
        private readonly AuthServiceInterface $auth,
        private readonly TimezoneServiceInterface $timezone,
        private readonly ModuleLabels $moduleLabels,
    ) {}

    /**
     * When its data would go, what the law would keep and which modules would not follow.
     */
    public function preview(Request $request): JsonResponse
    {
        try {
            $preview = $this->deletions->preview($this->userId($request));
        } catch (AccountDeletionRefusedException $refused) {
            return $this->refusal($refused->reason);
        }

        return response()->json($this->describe($preview), 200, self::NO_STORE);
    }

    public function store(DeleteAccountRequest $request): JsonResponse
    {
        $userId = $this->userId($request);

        try {
            // Before the code: a deletion that would be refused anyway uses none up
            $this->deletions->preview($userId);
            $this->proveSecondFactor($userId, $request->code());
            $requested = $this->deletions->request($userId, AccountDeletionReason::OwnRequest);
        } catch (AccountDeletionRefusedException $refused) {
            return $this->refusal($refused->reason);
        } catch (TwoFactorException) {
            return response()->json(['message' => __('two_factor.unavailable')], 503, self::NO_STORE);
        }

        $this->leaveSession($request, $userId);

        return response()->json([
            'dueAt' => $this->timezone->iso($requested->deletion->dueAt),
            'mailed' => ! $requested->mailFailed,
        ], 200, self::NO_STORE);
    }

    /**
     * The account is already out, and every session of it with it: whatever fails here is logged, stops
     * nothing else and never answers that the deletion failed.
     */
    private function leaveSession(Request $request, string $userId): void
    {
        $steps = [
            $this->auth->logout(...),
            static fn () => $request->session()->invalidate(),
            static fn () => $request->session()->regenerateToken(),
            // Pages kept encrypted in the browser's history (private messages) become unreadable
            static fn () => Inertia::clearHistory(),
        ];

        foreach ($steps as $step) {
            try {
                $step();
            } catch (Throwable $exception) {
                Log::error('Leaving the session after asking for an account deletion failed; the account is out all the same.', [
                    'user_id' => $userId,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    /**
     * @throws ValidationException
     */
    private function proveSecondFactor(string $userId, #[\SensitiveParameter] string $code): void
    {
        if (! $this->secondFactor->isRequired($userId)) {
            return;
        }

        if ($code === '') {
            throw ValidationException::withMessages(['code' => __('account_deletion.validation.code')]);
        }

        if (! $this->secondFactor->accepts($userId, $code)) {
            throw ValidationException::withMessages(['code' => __('two_factor.profile.invalid_code')]);
        }
    }

    /**
     * @return array{dueAt: string|null, retained: list<array{label: string, until: string|null, atLeast: bool, restErased: bool, reason: string|null}>, inactiveModules: list<string>, undeclaredModules: list<string>, uninstalledModules: list<string>, associationMember: bool}
     */
    private function describe(AccountDeletionPreviewDTO $preview): array
    {
        return [
            'dueAt' => $this->timezone->iso($preview->dueAt),
            'retained' => array_map(static fn (PersonalDataSourceErasureDTO $source): array => [
                'label' => $source->label,
                // A calendar day, not an instant: no time zone may move it. Null when it has no end
                'until' => $source->erasure->retainedUntil?->format('Y-m-d'),
                'atLeast' => $source->erasure->atLeast,
                // Only a part of it stays, the one nobody can tell whose it is (core#1381)
                'restErased' => $source->erasure->restErased,
                // Never `forStaff`: only whoever answers a request reads it
                'reason' => $source->erasure->retentionReason,
            ], $preview->retained),
            'inactiveModules' => $this->moduleLabels->of($preview->modulesLeftOut->inactive),
            'undeclaredModules' => $this->moduleLabels->of($preview->modulesLeftOut->undeclared),
            // Already by the name people read: they are no longer there to be looked up
            'uninstalledModules' => $preview->modulesLeftOut->uninstalled,
            'associationMember' => $preview->associationMember,
        ];
    }

    private function refusal(AccountDeletionRefusal $reason): JsonResponse
    {
        $status = match ($reason) {
            AccountDeletionRefusal::Impersonating => 403,
            AccountDeletionRefusal::GracePeriodUnavailable, AccountDeletionRefusal::PersonalDataUnavailable => 503,
            default => 409,
        };

        return response()->json(
            ['message' => __('account_deletion.refused.'.$reason->value), 'reason' => $reason->value],
            $status,
            self::NO_STORE,
        );
    }

    private function userId(Request $request): string
    {
        /** @var UserModel $user */
        $user = $request->user();

        return (string) $user->id;
    }
}
