<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\SystemErrors\Services\SystemErrorRecorderInterface;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\SystemErrors\Enums\SystemErrorNotice;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Pages\SystemErrorsPage;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\SystemErrorModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\SystemErrors\SystemErrorDatabase;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Columns\Column;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\SystemErrors\InteractsWithSystemErrors;
use Tests\TestCase;

/**
 * «Errores» (core#955): only `system_errors.view`, open errors first, and marking them as resolved
 * or ignored changes them for everybody (so never in a read-only impersonation).
 */
final class SystemErrorsPageTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use InteractsWithSystemErrors;
    use RefreshDatabase;

    private UserModel $watcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clearSystemErrors();
        $this->watcher = $this->editorWithPermissions([SystemErrorsInterface::PERMISSION]);
    }

    public function test_it_sits_in_system_with_its_slot_and_counts_open_errors(): void
    {
        $this->assertSame(PanelNavigationGroup::System->getLabel(), SystemErrorsPage::getNavigationGroup());
        $this->assertSame(50, SystemErrorsPage::getNavigationSort());
        $this->assertStringEndsWith('/admin/errores', SystemErrorsPage::getUrl());

        $this->assertNull(SystemErrorsPage::getNavigationBadge());
        $this->error();
        $this->error(['status' => SystemErrorStatus::Ignored]);
        $this->assertSame('1', SystemErrorsPage::getNavigationBadge());
        // Drawn on every panel page: the errors' own connection is closed again (where it is apart)
        $this->assertArrayNotHasKey(SystemErrorDatabase::CONNECTION, DB::getConnections());
    }

    public function test_a_count_that_fails_leaves_the_badge_out_and_the_menu_whole(): void
    {
        $this->error();
        // On PostgreSQL the row went through the errors' own connection, which stays open: closed
        // first, so the badge opens it again with the configuration below, which cannot connect
        DB::purge(SystemErrorDatabase::CONNECTION);
        config(['database.connections.'.SystemErrorDatabase::CONNECTION => [
            'driver' => 'sqlite',
            'database' => '/nonexistent/dir/system-errors.sqlite',
        ]]);

        $this->assertNull(SystemErrorsPage::getNavigationBadge());
        // And it leaves no connection of its own open behind
        $this->assertArrayNotHasKey(SystemErrorDatabase::CONNECTION, DB::getConnections());

        $this->actingAs($this->watcher);
        $this->get('/admin')->assertOk()->assertSee('Errores');
    }

    public function test_it_needs_the_permission(): void
    {
        $this->actingAs(UserModel::factory()->editor()->create());
        $this->get(SystemErrorsPage::getUrl())->assertForbidden();

        $this->actingAs($this->watcher);
        $this->get(SystemErrorsPage::getUrl())->assertOk()->assertSee('Errores');
    }

    public function test_the_list_shows_open_errors_by_default_and_filters_by_module(): void
    {
        $open = $this->error(['module' => 'forum']);
        $resolved = $this->error(['status' => SystemErrorStatus::Resolved]);
        $core = $this->error();
        $this->actingAs($this->watcher);

        Livewire::test(SystemErrorsPage::class)
            ->assertCanSeeTableRecords([$open, $core])
            ->assertCanNotSeeTableRecords([$resolved])
            ->assertSee('app/Example.php:42')
            ->filterTable('module', 'forum')
            ->assertCanSeeTableRecords([$open])
            ->assertCanNotSeeTableRecords([$core])
            ->filterTable('status', SystemErrorStatus::Resolved->value)
            ->filterTable('module', null)
            ->assertCanSeeTableRecords([$resolved]);
    }

    public function test_marking_as_resolved_ignoring_and_reopening(): void
    {
        $error = $this->error(['pending_notice' => SystemErrorNotice::New]);
        $this->actingAs($this->watcher);

        Livewire::test(SystemErrorsPage::class)
            ->callAction(TestAction::make('resolveError')->table($error))
            ->assertNotified(__('filament.system_errors.actions.resolved'));
        $error->refresh();
        $this->assertSame(SystemErrorStatus::Resolved, $error->status);
        $this->assertNull($error->pending_notice);
        $this->assertNotNull($error->status_changed_at);

        Livewire::test(SystemErrorsPage::class)
            ->filterTable('status', SystemErrorStatus::Resolved->value)
            ->callAction(TestAction::make('ignoreError')->table($error))
            ->assertNotified(__('filament.system_errors.actions.ignored'));
        $this->assertSame(SystemErrorStatus::Ignored, $error->refresh()->status);

        Livewire::test(SystemErrorsPage::class)
            ->filterTable('status', SystemErrorStatus::Ignored->value)
            ->callAction(TestAction::make('reopenError')->table($error))
            ->assertNotified(__('filament.system_errors.actions.reopened'));
        $error->refresh();
        $this->assertSame(SystemErrorStatus::Open, $error->status);
        $this->assertSame($error->occurrences, $error->summarized_occurrences);
    }

    #[DataProvider('impersonationModes')]
    public function test_changes_are_neither_offered_nor_made_while_impersonating(ImpersonationMode $mode): void
    {
        $open = $this->error();
        $resolved = $this->error(['status' => SystemErrorStatus::Resolved]);
        $this->actingAs($this->watcher);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $this->watcher, $mode, 'log-id');

        $page = Livewire::test(SystemErrorsPage::class)->instance();
        $this->assertInstanceOf(SystemErrorsPage::class, $page);
        $table = $page->getTable();
        foreach (['resolveError' => $open, 'ignoreError' => $open, 'reopenError' => $resolved] as $name => $record) {
            $this->assertTrue($table->getAction($name)?->record($record)->isHidden(), $name);
        }
        $this->assertFalse($table->getAction(RowDetailsAction::NAME)?->record($open)->isHidden());

        $this->assertFalse(app(SystemErrorsInterface::class)->markResolved($open->id));
        $this->assertFalse(app(SystemErrorsInterface::class)->ignore($open->id));
        $this->assertFalse(app(SystemErrorsInterface::class)->reopen($resolved->id));
        $this->assertSame(SystemErrorStatus::Open, $open->refresh()->status);
        $this->assertSame(SystemErrorStatus::Resolved, $resolved->refresh()->status);
    }

    public function test_each_change_is_offered_only_where_it_changes_something(): void
    {
        $this->actingAs($this->watcher);
        $page = Livewire::test(SystemErrorsPage::class)->instance();
        $this->assertInstanceOf(SystemErrorsPage::class, $page);
        $table = $page->getTable();

        foreach (SystemErrorStatus::cases() as $status) {
            $record = $this->error(['status' => $status]);
            $this->assertSame($status === SystemErrorStatus::Resolved, $table->getAction('resolveError')?->record($record)->isHidden());
            $this->assertSame($status === SystemErrorStatus::Ignored, $table->getAction('ignoreError')?->record($record)->isHidden());
            $this->assertSame($status === SystemErrorStatus::Open, $table->getAction('reopenError')?->record($record)->isHidden());
        }
    }

    public function test_an_error_thrown_in_a_library_says_where(): void
    {
        $this->error(['origin_file' => 'vendor/acme/lib/Thing.php', 'origin_line' => 7]);
        $this->actingAs($this->watcher);

        Livewire::test(SystemErrorsPage::class)->assertSee('app/Example.php:42 (lanzado en vendor/acme/lib/Thing.php:7)');
    }

    /**
     * @return array<string, array{ImpersonationMode}>
     */
    public static function impersonationModes(): array
    {
        return [
            'read only' => [ImpersonationMode::ReadOnly],
            'simulate' => [ImpersonationMode::Simulate],
        ];
    }

    public function test_the_table_fits_and_keeps_its_actions_in_one_menu(): void
    {
        $this->actingAs($this->watcher);
        $page = Livewire::test(SystemErrorsPage::class)->instance();
        $this->assertInstanceOf(SystemErrorsPage::class, $page);
        $table = $page->getTable();

        $visibleFrom = array_map(static fn (Column $column): ?string => $column->getVisibleFrom(), $table->getColumns());
        $this->assertSame([
            'exception_class' => null,
            'status' => null,
            'module' => 'sm',
            'occurrences' => 'md',
            'last_seen_at' => 'sm',
            'first_seen_at' => 'xl',
            'context' => '2xl',
            'status_changed_at' => '2xl',
        ], $visibleFrom);

        // Class names and paths have no spaces: they must break, or they widen the table on phones
        foreach (['exception_class', 'context'] as $name) {
            $this->assertStringContainsString('[overflow-wrap:anywhere]', (string) ($table->getColumn($name)?->getExtraAttributes()['class'] ?? ''), $name);
        }

        $actions = $table->getRecordActions();
        $this->assertCount(1, $actions);
        $this->assertInstanceOf(ActionGroup::class, $actions[0]);
        $this->assertSame(
            [RowDetailsAction::NAME, 'resolveError', 'ignoreError', 'reopenError'],
            array_map(static fn (Action|ActionGroup $action): ?string => $action instanceof Action ? $action->getName() : null, $actions[0]->getActions()),
        );
    }

    public function test_the_page_never_shows_an_errors_message(): void
    {
        $this->actingAs($this->watcher);
        app(SystemErrorRecorderInterface::class)
            ->reported(new RuntimeException('failed for secret@example.com'));

        Livewire::test(SystemErrorsPage::class)
            ->assertSee(RuntimeException::class)
            ->assertDontSee('secret@example.com');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function error(array $attributes = []): SystemErrorModel
    {
        $now = Carbon::now();

        return SystemErrorModel::query()->create([
            'fingerprint' => hash('sha256', uniqid('', true)),
            'exception_class' => RuntimeException::class,
            'file' => 'app/Example.php',
            'line' => 42,
            'module' => 'core',
            'context_type' => 'route',
            'context' => 'events.show',
            'occurrences' => 3,
            'summarized_occurrences' => 1,
            'status' => SystemErrorStatus::Open,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            ...$attributes,
        ]);
    }
}
