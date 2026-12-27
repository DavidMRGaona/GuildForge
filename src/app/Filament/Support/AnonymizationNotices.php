<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\DTOs\AnonymizationResultDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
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
     * could not be read, the uninstalled ones that left data behind (core#1070) and those that did not
     * say what they keep (core#1083). Empty when every installed module runs and has said it.
     *
     * @return list<Callout>
     */
    public static function beforeConfirming(): array
    {
        try {
            $modules = resolve(InactiveModulesInterface::class)->read();
            $inactive = array_values(array_diff($modules->inactive, $modules->uninstalled));
            $undeclared = array_values(array_diff(resolve(PersonalDataSourceRegistryInterface::class)->undeclaredModules(), $modules->inactive));
        } catch (Throwable $exception) {
            report($exception);

            return [
                Callout::make(__('filament.users.actions.anonymizeModal.modulesUnreadable'))
                    ->description(__('filament.users.actions.anonymizeModal.modulesUnreadableHelp'))
                    ->danger(),
            ];
        }

        $callouts = [];

        if ($inactive !== []) {
            $callouts[] = Callout::make(__('filament.users.actions.anonymizeModal.inactiveModules', ['modules' => implode(', ', $inactive)]))
                ->description(__('filament.users.actions.anonymizeModal.inactiveModulesHelp'))
                ->warning();
        }

        if ($modules->uninstalled !== []) {
            $callouts[] = Callout::make(__('filament.users.actions.anonymizeModal.uninstalledModules', ['modules' => implode(', ', $modules->uninstalled)]))
                ->description(__('filament.users.actions.anonymizeModal.uninstalledModulesHelp'))
                ->warning();
        }

        if ($undeclared !== []) {
            $callouts[] = Callout::make(__('filament.users.actions.anonymizeModal.undeclaredModules', ['modules' => implode(', ', $undeclared)]))
                ->description(__('filament.users.actions.anonymizeModal.undeclaredModulesHelp'))
                ->warning();
        }

        return $callouts;
    }

    public static function done(AnonymizationResultDTO $result): void
    {
        $notice = Notification::make()->title(__('filament.users.actions.anonymized'));

        if ($result->isComplete()) {
            $notice->success()->send();

            return;
        }

        $left = [];

        foreach ($result->needingReview() as $kept) {
            $left[] = __('filament.users.actions.'.($kept->erasure->restErased ? 'anonymizedPartToReview' : 'anonymizedToReview'), ['source' => $kept->label, 'reason' => $kept->erasure->retentionReason]);

            if ($kept->erasure->forStaff !== null) {
                $left[] = __('filament.data_requests.review.for_staff', ['note' => $kept->erasure->forStaff]);
            }
        }

        foreach ($result->retainedIndefinitely as $kept) {
            $left[] = __('filament.users.actions.anonymizedKeepingIndefinitely', ['source' => $kept->label, 'reason' => $kept->erasure->retentionReason]);
        }

        if ($result->inactiveModules !== []) {
            $left[] = __('filament.users.actions.anonymizedWithInactiveModules', ['modules' => implode(', ', $result->inactiveModules)]);
        }

        if ($result->undeclaredModules !== []) {
            $left[] = __('filament.users.actions.anonymizedWithUndeclaredModules', ['modules' => implode(', ', $result->undeclaredModules)]);
        }

        if ($result->addressUnreadable) {
            $left[] = __('filament.users.actions.anonymizedWithUnreadableAddress');
        }

        if ($result->followUpFailed) {
            $left[] = __('filament.data_requests.erase.follow_up_failed');
        }

        $notice->body(self::paragraphs($left))->warning()->persistent()->send();
    }

    /**
     * One paragraph each, so where one ends and the next begins can be seen. The panel draws the text of a
     * notice as HTML: labels, reasons and notes come from modules and from people, so all of it is escaped.
     *
     * @param  list<string>  $texts
     */
    private static function paragraphs(array $texts): string
    {
        return implode('', array_map(static fn (string $text): string => '<p>'.e($text).'</p>', $texts));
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
