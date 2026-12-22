<?php

declare(strict_types=1);

namespace App\Filament\Resources\MenuItemResource\Pages;

use App\Application\Navigation\Services\FooterMenusInterface;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Resources\MenuItemResource;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListMenuItems extends ListRecords
{
    use HasKnowledgeGuideAction;

    protected static string $resource = MenuItemResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            ...array_filter([$this->knowledgeGuideAction('core.panel.menu')]),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $menus = resolve(FooterMenusInterface::class);
        $tabs = [
            'header' => Tab::make(__('filament.menu_items.locations.header'))
                ->icon('heroicon-o-window')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('menu_items.location', MenuLocation::Header->value)),
        ];

        // The first footer menu always; the others once named or holding a link, so an unused one adds no tab
        $named = $menus->names();
        /** @var list<string> $used */
        $used = MenuItemModel::query()->toBase()->distinct()->pluck('location')->all();

        foreach (MenuLocation::footers() as $location) {
            if ($location !== MenuLocation::Footer && ! isset($named[$location->value]) && ! in_array($location->value, $used, true)) {
                continue;
            }

            $tabs[$location->value] = Tab::make($menus->label($location))
                ->icon('heroicon-o-bars-3-bottom-left')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('menu_items.location', $location->value));
        }

        // Links in a menu this version does not know (core#1035): on no menu of the site, so they need a place here
        $known = array_column(MenuLocation::cases(), 'value');

        if (array_diff($used, $known) !== []) {
            $tabs[MenuItemResource::UNKNOWN] = Tab::make(__('filament.menu_items.locations.unknown'))
                ->icon('heroicon-o-question-mark-circle')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotIn('menu_items.location', $known));
        }

        return $tabs;
    }
}
