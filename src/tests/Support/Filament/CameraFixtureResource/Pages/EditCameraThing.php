<?php

declare(strict_types=1);

namespace Tests\Support\Filament\CameraFixtureResource\Pages;

use App\Http\Middleware\AllowCameraOnThisPage;
use Filament\Resources\Pages\EditRecord;
use Tests\Support\Filament\CameraFixtureResource;

final class EditCameraThing extends EditRecord
{
    protected static string $resource = CameraFixtureResource::class;

    /**
     * @var string|array<string>
     */
    protected static string|array $routeMiddleware = [AllowCameraOnThisPage::class];
}
