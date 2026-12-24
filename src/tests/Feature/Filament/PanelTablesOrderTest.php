<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ArticleResource\Pages\ListArticles;
use App\Filament\Resources\EventResource\Pages\ListEvents;
use App\Filament\Resources\GalleryResource\Pages\ListGalleries;
use App\Filament\Resources\HeroSlideResource\Pages\ListHeroSlides;
use App\Filament\Resources\KnowledgeGuideResource\Pages\ListKnowledgeGuides;
use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use App\Filament\Resources\TagResource\Pages\ListTags;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Whatever a panel table is sorted by, its rows also go by their key (core#1282): PostgreSQL gives
 * rows that share a value in any order, so without it a page may skip some and repeat others.
 */
final class PanelTablesOrderTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    /**
     * @return array<string, array{class-string<HasTable>}>
     */
    public static function lists(): array
    {
        return [
            'articles' => [ListArticles::class],
            'events' => [ListEvents::class],
            'galleries' => [ListGalleries::class],
            'help guides' => [ListKnowledgeGuides::class],
            'hero slides' => [ListHeroSlides::class],
            'menu items' => [ListMenuItems::class],
            'roles' => [ListRoles::class],
            'tags' => [ListTags::class],
            'users' => [ListUsers::class],
        ];
    }

    /**
     * @param  class-string<HasTable>  $list
     */
    #[DataProvider('lists')]
    public function test_the_last_thing_a_list_is_sorted_by_is_the_key_of_its_records(string $list): void
    {
        // The order of the tags is written from the ones there are
        TagModel::factory()->create();

        $page = Livewire::test($list)->instance();
        $this->assertInstanceOf(HasTable::class, $page);

        $orders = $this->ordersOf($page);

        $this->assertGreaterThan(1, count($orders), 'The list has no order of its own.');
        $this->assertSame($page->getFilteredSortedTableQuery()?->getModel()->getQualifiedKeyName(), end($orders)['column'] ?? null);
    }

    public function test_a_column_somebody_sorts_by_keeps_the_key_after_it(): void
    {
        $page = Livewire::test(ListEvents::class)->call('sortTable', 'title')->instance();
        $this->assertInstanceOf(HasTable::class, $page);

        $columns = array_map(static fn (array $order): mixed => $order['column'] ?? null, $this->ordersOf($page));

        $this->assertSame('title', $columns[0]);
        $this->assertSame('events.id', end($columns));
    }

    public function test_events_that_start_at_the_same_time_come_once_and_only_once(): void
    {
        $events = EventModel::factory()->count(12)->create(['start_date' => '2026-03-14 17:00:00', 'end_date' => '2026-03-14 20:00:00']);
        $list = Livewire::test(ListEvents::class)->set('tableRecordsPerPage', 5);

        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $list->call('gotoPage', $page);
            $table = $list->instance();
            $this->assertInstanceOf(HasTable::class, $table);
            $records = $table->getTableRecords();
            $this->assertInstanceOf(LengthAwarePaginator::class, $records);
            foreach ($records->items() as $event) {
                $this->assertInstanceOf(EventModel::class, $event);
                $seen[] = $event->id;
            }
        }

        $this->assertEqualsCanonicalizing($events->modelKeys(), $seen);
    }

    public function test_a_table_of_a_module_has_it_too_unless_it_says_otherwise(): void
    {
        $page = Livewire::test(ListTags::class)->instance();
        $this->assertInstanceOf(HasTable::class, $page);

        $this->assertTrue(Table::make($page)->hasDefaultKeySort());
        $this->assertFalse(Table::make($page)->defaultKeySort(false)->hasDefaultKeySort());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ordersOf(HasTable $page): array
    {
        return array_values($page->getFilteredSortedTableQuery()?->getQuery()->orders ?? []);
    }
}
