<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DetachBulkAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ImportAction;
use Filament\Actions\RestoreBulkAction;

/**
 * Modal headings that name the kind of record keep it in sentence case («Crear tipo de documento»,
 * core#1237). Filament capitalises every word of the label in the action itself, where BaseResource
 * cannot reach, so these are all the actions of the package that do it. Resources, related tables and
 * widgets of the core and the modules get it; an action that writes its own heading keeps it. Actions
 * on a single record (edit, view, delete) name the record by its title and are not touched.
 */
final class ModalHeadings
{
    private const array ONE_RECORD = [
        CreateAction::class => 'filament-actions::create.single.modal.heading',
        AssociateAction::class => 'filament-actions::associate.single.modal.heading',
        AttachAction::class => 'filament-actions::attach.single.modal.heading',
    ];

    private const array SEVERAL_RECORDS = [
        ImportAction::class => 'filament-actions::import.modal.heading',
        ExportAction::class => 'filament-actions::export.modal.heading',
        ExportBulkAction::class => 'filament-actions::export.modal.heading',
        DeleteBulkAction::class => 'filament-actions::delete.multiple.modal.heading',
        ForceDeleteBulkAction::class => 'filament-actions::force-delete.multiple.modal.heading',
        RestoreBulkAction::class => 'filament-actions::restore.multiple.modal.heading',
        DetachBulkAction::class => 'filament-actions::detach.multiple.modal.heading',
        DissociateBulkAction::class => 'filament-actions::dissociate.multiple.modal.heading',
    ];

    public static function apply(): void
    {
        foreach (self::ONE_RECORD as $class => $heading) {
            $class::configureUsing(static fn (Action $action): Action => $action->modalHeading(
                static fn (Action $action): string => self::heading($heading, $action->getModelLabel()),
            ));
        }

        foreach (self::SEVERAL_RECORDS as $class => $heading) {
            $class::configureUsing(static fn (Action $action): Action => $action->modalHeading(
                static fn (Action $action): string => self::heading($heading, $action->getPluralModelLabel()),
            ));
        }
    }

    private static function heading(string $key, ?string $label): string
    {
        return __($key, ['label' => SentenceCase::lowerFirst((string) $label)]);
    }
}
