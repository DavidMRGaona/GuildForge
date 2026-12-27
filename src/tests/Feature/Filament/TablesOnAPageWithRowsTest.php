<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Domain\Authorization\Enums\RoleAuditEvent;
use App\Domain\Authorization\Enums\RoleAuditSource;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\RelationManagers\RoleAuditRelationManager;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Filament\PaginatedTagsFixtureWidget;
use Tests\TestCase;

/**
 * Whatever takes the last row out of a page of a list, the list goes to the last page with rows (core#1347)
 */
final class TablesOnAPageWithRowsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    public function test_a_list_goes_to_the_page_before_once_the_last_row_of_its_last_page_is_deleted(): void
    {
        while (RoleModel::query()->count() < 11) {
            $number = RoleModel::query()->count();
            RoleModel::query()->create(['name' => "zz-{$number}", 'display_name' => "Zz {$number}"]);
        }

        $page = Livewire::test(ListRoles::class)->set('tableRecordsPerPage', 10)->call('setPage', 2);
        $rows = $this->rows($page);
        $this->assertCount(1, $rows);

        $page->callAction(TestAction::make(DeleteAction::class)->table($rows[0]));

        $this->assertSame(10, RoleModel::query()->count());
        $this->assertShows($page, page: 1, rows: 10);
    }

    /**
     * With the pagination Filament gives every table widget, which does not say how many pages there are, too
     */
    #[TestWith([null])]
    #[TestWith(['Default'])]
    public function test_a_widget_with_its_own_page_name_goes_to_the_last_page_with_rows(?string $mode): void
    {
        $this->tags(11);
        $page = $this->tagsWidget(['mode' => $mode])->call('gotoPage', 3, 'tagsPage');
        $this->assertShows($page, page: 3, rows: 1);

        $page->callAction(TestAction::make(DeleteAction::class)->table($this->rows($page)[0]));

        $this->assertShows($page, page: 2, rows: 5);
        $this->assertSame(['tagsPage' => 2], $page->get('paginators'));
    }

    #[TestWith([null])]
    #[TestWith(['Default'])]
    public function test_a_list_whose_rows_somebody_else_took_away_goes_to_the_last_page_with_rows(?string $mode): void
    {
        $this->tags(16);
        $page = $this->tagsWidget(['mode' => $mode])->call('gotoPage', 4, 'tagsPage');

        TagModel::query()->where('name', '>', 'Tag 07')->delete();
        $page->call('$refresh');

        $this->assertShows($page, page: 2, rows: 2);
    }

    #[TestWith([null])]
    #[TestWith(['Default'])]
    public function test_a_list_left_without_rows_goes_to_its_first_page(?string $mode): void
    {
        $this->tags(6);
        $page = $this->tagsWidget(['mode' => $mode])->call('gotoPage', 2, 'tagsPage');

        TagModel::query()->delete();
        $page->call('$refresh');

        $this->assertShows($page, page: 1, rows: 0);
    }

    public function test_an_address_with_a_page_that_is_gone_opens_the_last_one(): void
    {
        $this->tags(6);

        $page = Livewire::withQueryParams(['tagsPage' => 9])->test(PaginatedTagsFixtureWidget::class);

        $this->assertShows($page, page: 2, rows: 1);
    }

    /**
     * Only the dialog is drawn: the list behind stays as it was, and is not read
     */
    public function test_a_dialog_that_opens_leaves_the_list_as_it_was(): void
    {
        $this->tags(11);
        $page = $this->tagsWidget()->call('gotoPage', 3, 'tagsPage');
        TagModel::query()->where('name', 'Tag 11')->delete();
        $delete = TestAction::make(DeleteAction::class)->table(TagModel::query()->where('name', 'Tag 01')->firstOrFail());

        $reads = $this->readsOfTheListDuring(static fn (): Testable => $page->mountAction($delete)->assertActionMounted($delete));

        $this->assertSame([], $reads);
        $this->assertSame(['tagsPage' => 3], $page->get('paginators'));
    }

    public function test_the_list_of_a_relation_goes_to_the_last_page_with_rows(): void
    {
        $user = UserModel::factory()->create();

        foreach (range(1, 11) as $number) {
            (new RoleAuditEntryModel)->forceFill([
                'event' => RoleAuditEvent::Assigned->value,
                'source' => RoleAuditSource::Panel->value,
                'user_id' => $user->id,
                'role_name' => "role-{$number}",
                'created_at' => now()->subDays($number),
            ])->save();
        }

        $page = Livewire::test(RoleAuditRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
            ->set('tableRecordsPerPage', 10)
            ->call('setPage', 2);
        $this->assertShows($page, page: 2, rows: 1);

        RoleAuditEntryModel::query()->where('role_name', 'role-11')->delete();
        $page->call('$refresh');

        $this->assertShows($page, page: 1, rows: 10);
    }

    /**
     * What it takes to draw a page is read once (the count too, unless the pagination is simple), and
     * again only when the list moves. A simple one counts then, never before
     */
    #[TestWith(['Default', 1, 11, 2])]
    #[TestWith(['Default', 3, 11, 2])]
    #[TestWith(['Default', 3, 10, 4])]
    #[TestWith([null, 1, 11, 1])]
    #[TestWith([null, 3, 11, 1])]
    #[TestWith([null, 3, 10, 3])]
    public function test_only_a_list_that_moves_reads_its_rows_again(?string $mode, int $page, int $tagsLeft, int $expectedReads): void
    {
        $this->tags(11);
        $widget = $this->tagsWidget(['mode' => $mode])->call('gotoPage', $page, 'tagsPage');
        TagModel::query()->where('name', '>', sprintf('Tag %02d', $tagsLeft))->delete();

        $reads = $this->readsOfTheListDuring(static fn (): Testable => $widget->call('$refresh'));

        $this->assertCount($expectedReads, $reads, implode("\n", $reads));
    }

    public function test_a_list_that_has_not_loaded_its_rows_yet_is_not_asked_for_them(): void
    {
        $this->tags(6);
        $page = $this->tagsWidget(['loadsLater' => true])->call('gotoPage', 3, 'tagsPage');
        $this->assertSame(['tagsPage' => 3], $page->get('paginators'));

        $page->call('loadTable');

        $this->assertShows($page, page: 2, rows: 1);
    }

    /**
     * Rows that do not come from a query cannot be counted: the first page is the one sure to have some
     */
    public function test_simple_pages_of_rows_without_a_query_go_to_the_first_one(): void
    {
        $this->tags(6);
        $page = $this->tagsWidget(['hasQuery' => false])->call('gotoPage', 2, 'tagsPage');
        $this->assertShows($page, page: 2, rows: 1);

        TagModel::query()->where('name', 'Tag 06')->delete();
        $page->call('$refresh');

        $this->assertShows($page, page: 1, rows: 5);
    }

    /**
     * Its pages have no number
     */
    public function test_cursor_pagination_stays_as_it_is(): void
    {
        $this->tags(6);
        $page = $this->tagsWidget(['mode' => 'Cursor']);
        $records = $page->instance()->getTableRecords();
        $this->assertInstanceOf(CursorPaginator::class, $records);
        $cursor = $records->nextCursor()?->encode();
        $this->assertIsString($cursor);

        $page->call('gotoPage', $cursor, 'tagsPage')->assertOk();

        $this->assertCount(1, $this->rows($page));
        $this->assertSame(['tagsPage' => $cursor], $page->get('paginators'));
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return Testable<PaginatedTagsFixtureWidget>
     */
    private function tagsWidget(array $properties = []): Testable
    {
        return Livewire::test(PaginatedTagsFixtureWidget::class, $properties)->assertOk();
    }

    private function tags(int $count): void
    {
        foreach (range(1, $count) as $number) {
            TagModel::factory()->create(['name' => sprintf('Tag %02d', $number)]);
        }
    }

    /**
     * @param  Testable<*>  $page
     * @return list<mixed>
     */
    private function rows(Testable $page): array
    {
        $table = $page->instance();
        $this->assertInstanceOf(HasTable::class, $table);

        $records = $table->getTableRecords();

        return array_values($records instanceof Collection ? $records->all() : $records->items());
    }

    /**
     * The counts and the pages of tags asked of the database meanwhile
     *
     * @param  Closure(): mixed  $request
     * @return list<string>
     */
    private function readsOfTheListDuring(Closure $request): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            static fn (string $sql): bool => str_contains($sql, 'from "tags"') && (str_contains($sql, 'count(*)') || str_contains($sql, ' offset ')),
        ));
    }

    /**
     * @param  Testable<*>  $list
     */
    private function assertShows(Testable $list, int $page, int $rows): void
    {
        $table = $list->instance();
        $this->assertInstanceOf(HasTable::class, $table);
        $this->assertSame($page, $table->getTablePage());
        $shown = $this->rows($list);
        $this->assertCount($rows, $shown);
        $list->assertCanSeeTableRecords($shown);
    }
}
