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
 * For the pages that offer «Restaurar» (core#1271). Filament reads the account again when the dialog is
 * confirmed and, when the action no longer applies, does nothing and says nothing. So an account anonymized
 * or restored while the dialog was open is told of here, before that. Decides nothing: the service does.
 */
trait TellsOfAccountsNotRestored
{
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
