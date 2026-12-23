<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\MenuItems;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Where a link of the menu leads (core#1240): the page's name, or the address when it has no page.
 */
final class MenuLinkColumnTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string ADDRESS = 'https://www.example.org/ayuda';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    public function test_a_link_to_an_address_shows_it_in_the_list_and_in_the_details(): void
    {
        $link = $this->link(['url' => self::ADDRESS]);

        $list = Livewire::test(ListMenuItems::class)->assertSee(self::ADDRESS);

        $this->assertSame(self::ADDRESS, $this->shownFor($list, $link));
        $this->assertStringContainsString(self::ADDRESS, $this->detailsOf($list, $link));
    }

    public function test_a_link_to_a_page_shows_the_name_of_the_page(): void
    {
        $calendar = $this->link(['route' => 'calendar']);
        $legal = $this->link(['route' => 'legal.show', 'route_params' => ['slug' => 'aviso-legal']]);
        // Its page goes first, as in the menu itself
        $both = $this->link(['route' => 'calendar', 'url' => self::ADDRESS]);
        $gone = $this->link(['route' => 'gone.index']);

        $list = Livewire::test(ListMenuItems::class);

        $this->assertSame(__('navigation.routes.calendar'), $this->shownFor($list, $calendar));
        $this->assertSame(__('navigation.routes.legal_notice'), $this->shownFor($list, $legal));
        $this->assertSame(__('navigation.routes.calendar'), $this->shownFor($list, $both));
        $this->assertSame('gone.index', $this->shownFor($list, $gone));
        $this->assertStringContainsString(__('navigation.routes.calendar'), $this->detailsOf($list, $calendar));
    }

    public function test_a_link_that_leads_nowhere_shows_a_dash(): void
    {
        $parent = $this->link([]);

        $this->assertSame('-', $this->shownFor(Livewire::test(ListMenuItems::class), $parent));
    }

    public function test_the_list_is_searched_and_sorted_as_before(): void
    {
        $first = $this->link(['label' => 'Ayuda', 'url' => self::ADDRESS]);
        $second = $this->link(['label' => 'Zona de juego', 'route' => 'calendar']);

        $list = Livewire::test(ListMenuItems::class);
        $page = $list->instance();
        $this->assertInstanceOf(ListMenuItems::class, $page);
        $column = $page->getTable()->getColumn('route');
        $this->assertNotNull($column);
        $this->assertFalse($column->isSortable());
        $this->assertFalse($column->isSearchable());

        $list->searchTable('Zona')
            ->assertCanSeeTableRecords([$second])
            ->assertCanNotSeeTableRecords([$first])
            ->searchTable('')
            ->sortTable('label', 'desc')
            ->assertOk()
            ->assertCanSeeTableRecords([$first, $second]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function link(array $attributes): MenuItemModel
    {
        return MenuItemModel::factory()->create([...['url' => null, 'route' => null, 'route_params' => null], ...$attributes]);
    }

    /**
     * The text of the cell as it is drawn: a column's formatter alone says nothing of a blank cell
     *
     * @param  Testable<ListMenuItems>  $list
     */
    private function shownFor(Testable $list, MenuItemModel $link): string
    {
        foreach (RowDetailsAction::entries($list->instance()->getTable(), $link) as $entry) {
            if ($entry['name'] === 'route') {
                return trim(strip_tags($entry['html']->toHtml()));
            }
        }

        self::fail('The list has no column with where the link leads.');
    }

    /**
     * @param  Testable<ListMenuItems>  $list
     */
    private function detailsOf(Testable $list, MenuItemModel $link): string
    {
        $details = $list->instance()->getTable()->getAction(RowDetailsAction::NAME)?->record($link)->getModalContent();

        return $details instanceof View ? $details->render() : (string) $details?->toHtml();
    }
}
