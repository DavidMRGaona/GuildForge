<?php

declare(strict_types=1);

namespace App\Infrastructure\Navigation\Listeners;

use App\Domain\Modules\Events\ModuleEnabled;
use App\Domain\Navigation\Repositories\MenuItemRepositoryInterface;

/**
 * Reactivates the module's public menu links that disabling it switched off; those an
 * admin had switched off by hand stay off. Nothing is created here: a module's
 * registerNavigation() describes the admin panel sidebar, and its pages reach the
 * public menu only through the menu editor or the module's own seeders.
 */
final readonly class ActivateMenuItemsOnModuleEnabled
{
    public function __construct(
        private MenuItemRepositoryInterface $menuItemRepository,
    ) {}

    public function handle(ModuleEnabled $event): void
    {
        $this->menuItemRepository->activateByModule($event->moduleName);
    }
}
