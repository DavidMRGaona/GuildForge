<?php

declare(strict_types=1);

namespace Tests\Support\Filament\CameraFixtureResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Tests\Support\Filament\CameraFixtureResource;

/**
 * The list of the resource: no scanner, so no camera.
 */
final class ListCameraThings extends ListRecords
{
    protected static string $resource = CameraFixtureResource::class;
}
