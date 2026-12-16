<?php

declare(strict_types=1);

namespace Tests\Support\Analytics\ExampleModule\Filament\Resources\ExampleThingResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Tests\Support\Analytics\ExampleModule\Filament\Resources\ExampleThingResource;

final class ListExampleThings extends ListRecords
{
    protected static string $resource = ExampleThingResource::class;
}
