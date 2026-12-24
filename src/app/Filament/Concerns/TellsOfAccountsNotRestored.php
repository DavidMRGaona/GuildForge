<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Application\AccountDeletion\Services\AccountRestorationInterface;
use App\Domain\AccountDeletion\Enums\AccountRestorationOutcome;
use App\Filament\Actions\RestoreAccountAction;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Arr;

/**
 * For the pages that offer «Restaurar» (core#1271). Filament reads the account again when the button is
 * pressed and when its dialog is confirmed and, if the action no longer applies, does nothing and says
 * nothing. So an account anonymized or restored since the page was drawn is told of here. Decides nothing:
 * the service does.
 */
trait TellsOfAccountsNotRestored
{
    use ChecksPermissions;

    /** The account whose «Restaurar» dialog was open when the request came */
    private ?string $accountBeingRestored = null;

    /**
     * Before Filament closes a dialog whose action no longer applies. Only one that opened is here, so whoever
     * confirms it was allowed to restore the account.
     */
    #[Unexposed]
    public function hydrateTellsOfAccountsNotRestored(): void
    {
        $mounted = Arr::last($this->mountedActions ?? []) ?? [];

        $this->accountBeingRestored = ($mounted['name'] ?? null) === RestoreAccountAction::NAME
            ? $this->accountOfMountedAction($mounted)
            : null;
    }

    /**
     * A dialog that did not open because the account changed. Nobody else is told: the button may be missing
     * for want of the permission, and the account named here comes from the browser.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $context
     */
    #[Exposed]
    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        $result = parent::mountAction($name, $arguments, $context);

        if ($name === RestoreAccountAction::NAME && ($this->mountedActions ?? []) === [] && self::userCan('users.delete')) {
            $userId = $this->accountOfMountedAction(['context' => $context]);
            $why = $userId === null ? null : app(AccountRestorationInterface::class)->obstacle($userId);

            if ($why instanceof AccountRestorationOutcome) {
                RestoreAccountAction::tellNotRestored($why, $this);
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[Exposed]
    public function callMountedAction(array $arguments = []): mixed
    {
        $why = $this->accountBeingRestored === null ? null : app(AccountRestorationInterface::class)->obstacle($this->accountBeingRestored);

        if ($why instanceof AccountRestorationOutcome) {
            RestoreAccountAction::tellNotRestored($why, $this);
            $this->unmountAction();

            return null;
        }

        return parent::callMountedAction($arguments);
    }

    /**
     * @param  array<string, mixed>  $mounted
     */
    abstract protected function accountOfMountedAction(array $mounted): ?string;
}
