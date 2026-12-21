<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\DTOs\AnonymizationResultDTO;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Throwable;

/**
 * What the panel says about an anonymization's reach (core#1055), the same from the user page and
 * the users table: before confirming, since it cannot be repeated afterwards (the action hides and
 * the address is gone), and once it is done. Module names and source keys only, never the person.
 */
final class AnonymizationNotices
{
    /**
     * For the top of the confirmation dialog: the modules that would keep their data, or that they
     * could not be read. Empty when every installed module runs.
     *
     * @return list<Callout>
     */
    public static function beforeConfirming(): array
    {
        try {
            $modules = resolve(InactiveModulesInterface::class)->names();
        } catch (Throwable $exception) {
            report($exception);

            return [
                Callout::make(__('filament.users.actions.anonymizeModal.modulesUnreadable'))
                    ->description(__('filament.users.actions.anonymizeModal.modulesUnreadableHelp'))
                    ->danger(),
            ];
        }

        if ($modules === []) {
            return [];
        }

        return [
            Callout::make(__('filament.users.actions.anonymizeModal.inactiveModules', ['modules' => implode(', ', $modules)]))
                ->description(__('filament.users.actions.anonymizeModal.inactiveModulesHelp'))
                ->warning(),
        ];
    }

    public static function done(AnonymizationResultDTO $result): void
    {
        $notice = Notification::make()->title(__('filament.users.actions.anonymized'));

        if ($result->isComplete()) {
            $notice->success()->send();

            return;
        }

        $left = [];

        if ($result->inactiveModules !== []) {
            $left[] = __('filament.users.actions.anonymizedWithInactiveModules', ['modules' => implode(', ', $result->inactiveModules)]);
        }

        if ($result->addressUnreadable) {
            $left[] = __('filament.users.actions.anonymizedWithUnreadableAddress');
        }

        $notice->body(implode(' ', $left))->warning()->persistent()->send();
    }

    /** Nothing changed: what to fix */
    public static function failed(PersonalDataErasureFailedException $exception): void
    {
        Notification::make()
            ->title(__('filament.users.actions.anonymizeFailed', ['sources' => implode(', ', $exception->failedSources)]))
            ->danger()
            ->persistent()
            ->send();
    }
}
