<?php

declare(strict_types=1);

namespace Tests\Support\Filament\ModalCreateFixtureResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Tests\Support\Filament\ModalCreateFixtureResource;

/**
 * One create button with Filament's heading and another that writes its own.
 */
final class ListModalCreateThings extends ListRecords
{
    protected static string $resource = ModalCreateFixtureResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            CreateAction::make('createWithOwnHeading')->modalHeading('Alta en el Registro Mercantil'),
        ];
    }

    /**
     * The resource's routes are not registered in the panel.
     */
    public function getBreadcrumbs(): array
    {
        return [];
    }
}
