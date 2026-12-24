<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Pages\BotsPage;
use App\Filament\Pages\MediaLibraryPage;
use App\Filament\Pages\Settings\MailStatisticsPage;
use App\Filament\Pages\Settings\PrivacySettings;
use App\Filament\Resources\ArticleResource\Pages\ListArticles;
use App\Filament\Resources\EventResource\Pages\ListEvents;
use App\Filament\Resources\GalleryResource\Pages\ListGalleries;
use App\Filament\Resources\HeroSlideResource\Pages\ListHeroSlides;
use App\Filament\Resources\KnowledgeGuideResource\Pages\ListKnowledgeGuides;
use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use App\Filament\Resources\RoleResource\RelationManagers\RoleAuditRelationManager as RoleHistory;
use App\Filament\Resources\TagResource\Pages\ListTags;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\RelationManagers\ImpersonationsAsImpersonatorRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\ImpersonationsAsTargetRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\RoleAuditRelationManager as AccountRoleHistory;
use App\Filament\Widgets\InactiveRolesWidget;
use App\Filament\Widgets\MailOptOutWidget;
use App\Filament\Widgets\RecentArticlesWidget;
use App\Filament\Widgets\SearchMissesWidget;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\Persistence\Eloquent\Models\PrivacyRetentionChangeModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Panel tables fit their container (core#383): row actions sit in one menu, secondary columns
 * show from the width where they fit and the main text column wraps instead of widening the table.
 */
final class PanelTablesFitTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** Its own constant: with the class beside it, 'route' reads as a call to ListMenuItems::route() */
    private const string MENU_LINK = 'route';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    /**
     * @return array<string, array{class-string<HasTable>, list<string>}>
     */
    public static function rowActionMenus(): array
    {
        return [
            'help guides' => [ListKnowledgeGuides::class, ['rowDetails', 'edit', 'hide', 'show', 'feature', 'delete']],
            'tags' => [ListTags::class, ['rowDetails', 'edit', 'delete']],
            'users' => [ListUsers::class, ['rowDetails', 'edit', 'sendVerificationEmail', 'sendPasswordResetEmail', 'impersonate', 'deactivate', 'keepDeactivated', 'restore', 'anonymize']],
            'menu items' => [ListMenuItems::class, ['rowDetails', 'edit', 'delete']],
            'roles' => [ListRoles::class, ['rowDetails', 'edit', 'delete']],
            'bots' => [BotsPage::class, ['rowDetails', 'edit']],
        ];
    }

    /**
     * Labelled row actions took 120-200 px and pushed the table past its container: they go in
     * one menu, which takes the room of a single icon, and none of them is lost on the way.
     *
     * @param  class-string<HasTable>  $page
     * @param  list<string>  $expected
     */
    #[DataProvider('rowActionMenus')]
    public function test_row_actions_sit_in_a_single_menu(string $page, array $expected): void
    {
        $actions = $this->table($page)->getRecordActions();

        $this->assertCount(1, $actions);
        $group = $actions[0];
        $this->assertInstanceOf(ActionGroup::class, $group);
        $this->assertEqualsCanonicalizing($expected, array_keys($group->getFlatActions()));
    }

    /**
     * Tables whose only row action is «Ver detalles»: the whole row opens the record, so it shows
     * as one icon instead of a menu with a single entry.
     *
     * @return array<string, array{class-string<HasTable>}>
     */
    public static function tablesWithOnlyRowDetails(): array
    {
        return [
            'events' => [ListEvents::class],
            'articles' => [ListArticles::class],
            'galleries' => [ListGalleries::class],
            'hero slides' => [ListHeroSlides::class],
            'recent articles' => [RecentArticlesWidget::class],
        ];
    }

    /**
     * @param  class-string<HasTable>  $page
     */
    #[DataProvider('tablesWithOnlyRowDetails')]
    public function test_row_details_is_the_only_row_action_where_there_was_none(string $page): void
    {
        $actions = $this->table($page)->getRecordActions();

        $this->assertCount(1, $actions);
        $this->assertInstanceOf(Action::class, $actions[0]);
        $this->assertSame(RowDetailsAction::NAME, $actions[0]->getName());
    }

    /**
     * Every list table of the panel.
     *
     * @return array<string, array{class-string<HasTable>}>
     */
    public static function panelTables(): array
    {
        return [
            'events' => [ListEvents::class],
            'help guides' => [ListKnowledgeGuides::class],
            'tags' => [ListTags::class],
            'users' => [ListUsers::class],
            'menu items' => [ListMenuItems::class],
            'hero slides' => [ListHeroSlides::class],
            'articles' => [ListArticles::class],
            'galleries' => [ListGalleries::class],
            'roles' => [ListRoles::class],
            'bots' => [BotsPage::class],
            'recent articles' => [RecentArticlesWidget::class],
            'mail opt-outs' => [MailOptOutWidget::class],
            'email log' => [MailStatisticsPage::class],
            'privacy history' => [PrivacySettings::class],
            'history of a role' => [RoleHistory::class],
            'role history of an account' => [AccountRoleHistory::class],
            'impersonations of an account' => [ImpersonationsAsTargetRelationManager::class],
            'impersonations by an account' => [ImpersonationsAsImpersonatorRelationManager::class],
        ];
    }

    /**
     * A column hidden below some width must still be readable on a phone (core#399).
     *
     * @param  class-string<HasTable>  $page
     */
    #[DataProvider('panelTables')]
    public function test_tables_that_hide_columns_offer_row_details(string $page): void
    {
        $table = $this->table($page);
        $hidesColumns = array_filter($table->getColumns(), fn (Column $column): bool => $column->getVisibleFrom() !== null);

        $this->assertNotEmpty($hidesColumns, 'Every panel table hides some column; update the list otherwise');
        $this->assertInstanceOf(Action::class, $table->getAction(RowDetailsAction::NAME));
    }

    /**
     * Icons and colour swatches sit in the middle of their column, under its heading.
     *
     * @param  class-string<HasTable>  $page
     */
    #[DataProvider('panelTables')]
    public function test_icon_columns_are_centred(string $page): void
    {
        foreach ($this->table($page)->getColumns() as $column) {
            if ($column instanceof IconColumn || $column instanceof ColorColumn) {
                $this->assertSame(Alignment::Center, $column->getAlignment(), "Column {$column->getName()} is not centred");
            }
        }
    }

    /**
     * Short counters are centred too; text and badges stay at the start.
     *
     * @return array<string, array{class-string<HasTable>, string}>
     */
    public static function counterColumns(): array
    {
        return [
            'guides helpful' => [ListKnowledgeGuides::class, 'helpful'],
            'guides not helpful' => [ListKnowledgeGuides::class, 'not_helpful'],
            'tags events' => [ListTags::class, 'events_count'],
            'tags articles' => [ListTags::class, 'articles_count'],
            'tags galleries' => [ListTags::class, 'galleries_count'],
            'tags order' => [ListTags::class, 'sort_order'],
            'menu order' => [ListMenuItems::class, 'sort_order'],
            'hero slides order' => [ListHeroSlides::class, 'sort_order'],
            'galleries photos' => [ListGalleries::class, 'photos_count'],
            'roles users' => [ListRoles::class, 'users_count'],
            'roles permissions' => [ListRoles::class, 'permissions_count'],
            'searches without results' => [SearchMissesWidget::class, 'count'],
        ];
    }

    /**
     * @param  class-string<HasTable>  $page
     */
    #[DataProvider('counterColumns')]
    public function test_counters_are_centred(string $page, string $column): void
    {
        $this->assertSame(Alignment::Center, $this->column($page, $column)->getAlignment());
    }

    /**
     * The breakpoint each column shows from (null: always). Widths measured with the sidebar
     * open: the table has ~343 px on a phone, ~608-640 px from sm to lg (the fixed sidebar takes
     * 320 px from lg), 896 px from xl and 1152 px from 2xl.
     *
     * @return array<string, array{class-string<HasTable>, string, string|null}>
     */
    public static function columnBreakpoints(): array
    {
        return [
            'events title' => [ListEvents::class, 'title', null],
            'events published' => [ListEvents::class, 'is_published', null],
            'events date' => [ListEvents::class, 'start_date', 'sm'],
            'events image' => [ListEvents::class, 'image_public_id', 'md'],
            'events location' => [ListEvents::class, 'location', 'xl'],
            'events proposal status' => [ListEvents::class, 'proposal_status', '2xl'],
            'events proposer' => [ListEvents::class, 'proposer.display_name', '2xl'],

            'guides title' => [ListKnowledgeGuides::class, 'title', null],
            'guides status' => [ListKnowledgeGuides::class, 'status', null],
            'guides source' => [ListKnowledgeGuides::class, 'source', 'sm'],
            'guides featured' => [ListKnowledgeGuides::class, 'is_featured', 'md'],
            'guides audience' => [ListKnowledgeGuides::class, 'audience', 'xl'],
            'guides helpful' => [ListKnowledgeGuides::class, 'helpful', 'xl'],
            'guides not helpful' => [ListKnowledgeGuides::class, 'not_helpful', 'xl'],
            'guides category' => [ListKnowledgeGuides::class, 'category_id', '2xl'],

            'tags name' => [ListTags::class, 'name', null],
            'tags color' => [ListTags::class, 'color', null],
            'tags applies to' => [ListTags::class, 'applies_to', 'sm'],
            'tags events' => [ListTags::class, 'events_count', 'xl'],
            'tags articles' => [ListTags::class, 'articles_count', 'xl'],
            'tags galleries' => [ListTags::class, 'galleries_count', 'xl'],

            'users name' => [ListUsers::class, 'name', null],
            'users status' => [ListUsers::class, 'status', null],
            'users email' => [ListUsers::class, 'email', 'sm'],
            'users avatar' => [ListUsers::class, 'avatar_public_id', 'md'],
            'users roles' => [ListUsers::class, 'roles.display_name', 'xl'],
            'users verified' => [ListUsers::class, 'email_verified_at', '2xl'],
            'users two factor' => [ListUsers::class, 'two_factor', '2xl'],
            'users created' => [ListUsers::class, 'created_at', 'xl'],
            'users display name' => [ListUsers::class, 'display_name', '2xl'],

            'menu label' => [ListMenuItems::class, 'label', null],
            'menu active' => [ListMenuItems::class, 'is_active', null],
            'menu visibility' => [ListMenuItems::class, 'visibility', 'sm'],
            'menu module' => [ListMenuItems::class, 'module', 'md'],
            'menu link' => [ListMenuItems::class, 'route', 'xl'],
            'menu order' => [ListMenuItems::class, 'sort_order', 'sm'],

            'hero slides title' => [ListHeroSlides::class, 'title', null],
            'hero slides active' => [ListHeroSlides::class, 'is_active', null],
            'hero slides image' => [ListHeroSlides::class, 'image_public_id', 'sm'],
            'hero slides order' => [ListHeroSlides::class, 'sort_order', 'sm'],
            'hero slides subtitle' => [ListHeroSlides::class, 'subtitle', 'xl'],

            'articles title' => [ListArticles::class, 'title', null],
            'articles published' => [ListArticles::class, 'is_published', null],
            'articles publication date' => [ListArticles::class, 'published_at', 'sm'],
            'articles image' => [ListArticles::class, 'featured_image_public_id', 'md'],
            'articles author' => [ListArticles::class, 'author.display_name', 'xl'],
            'articles proposal status' => [ListArticles::class, 'proposal_status', '2xl'],
            'articles proposer' => [ListArticles::class, 'proposer.display_name', '2xl'],

            'galleries title' => [ListGalleries::class, 'title', null],
            'galleries published' => [ListGalleries::class, 'is_published', null],
            'galleries photos' => [ListGalleries::class, 'photos_count', 'sm'],
            'galleries featured' => [ListGalleries::class, 'is_featured', 'sm'],

            'roles display name' => [ListRoles::class, 'display_name', null],
            'roles users' => [ListRoles::class, 'users_count', null],
            'roles permissions' => [ListRoles::class, 'permissions_count', 'sm'],
            'roles protected' => [ListRoles::class, 'is_protected', 'sm'],
            'roles name' => [ListRoles::class, 'name', 'md'],
            'roles requires member' => [ListRoles::class, 'requires_association_member', 'xl'],
            'roles requires two factor' => [ListRoles::class, 'requires_two_factor', '2xl'],
            'roles created' => [ListRoles::class, 'created_at', '2xl'],

            'bots name' => [BotsPage::class, 'name', null],
            'bots module' => [BotsPage::class, 'module', 'sm'],
            'bots module state' => [BotsPage::class, 'module_state', 'sm'],
            'bots avatar' => [BotsPage::class, 'avatar_public_id', 'md'],
            'bots description' => [BotsPage::class, 'description', 'xl'],
            'bots created' => [BotsPage::class, 'created_at', '2xl'],

            'recent articles title' => [RecentArticlesWidget::class, 'title', null],
            'recent articles published' => [RecentArticlesWidget::class, 'published_at', null],
            'recent articles author' => [RecentArticlesWidget::class, 'author.display_name', 'sm'],

            // The settings cluster has a menu of its own beside the page from md: 400 px at 768, 320 at
            // 1024 (less than a phone), 576 at 1280 and 832 at 1536
            'mail opt-outs category' => [MailOptOutWidget::class, 'label', null],
            'mail opt-outs opted out' => [MailOptOutWidget::class, 'opted_out', null],
            'mail opt-outs percentage' => [MailOptOutWidget::class, 'percentage', null],
            'mail opt-outs eligible' => [MailOptOutWidget::class, 'eligible', 'xl'],
            'mail opt-outs section' => [MailOptOutWidget::class, 'section', '2xl'],
            'mail opt-outs digest' => [MailOptOutWidget::class, 'in_digest', '2xl'],

            'email log recipient' => [MailStatisticsPage::class, 'recipient', null],
            'email log status' => [MailStatisticsPage::class, 'status', null],
            'email log subject' => [MailStatisticsPage::class, 'subject', 'xl'],
            'email log date' => [MailStatisticsPage::class, 'created_at', 'xl'],
            'email log mailer' => [MailStatisticsPage::class, 'mailer', '2xl'],
            'email log error' => [MailStatisticsPage::class, 'error_message', '2xl'],

            'privacy history period' => [PrivacySettings::class, 'period', null],
            'privacy history date' => [PrivacySettings::class, 'created_at', 'xl'],
            'privacy history actor' => [PrivacySettings::class, 'actor_name', 'xl'],

            'history of a role date' => [RoleHistory::class, 'created_at', null],
            'history of a role event' => [RoleHistory::class, 'event', null],
            'history of a role account' => [RoleHistory::class, 'user_id', 'md'],
            'history of a role actor' => [RoleHistory::class, 'actor_id', 'md'],
            'history of a role changes' => [RoleHistory::class, 'changes', 'xl'],
            'history of a role role' => [RoleHistory::class, 'role_name', '2xl'],
            'history of a role source' => [RoleHistory::class, 'source', '2xl'],

            'role history of an account date' => [AccountRoleHistory::class, 'created_at', null],
            'role history of an account event' => [AccountRoleHistory::class, 'event', null],
            'role history of an account role' => [AccountRoleHistory::class, 'role_name', 'md'],
            'role history of an account actor' => [AccountRoleHistory::class, 'actor_id', 'md'],
            'role history of an account changes' => [AccountRoleHistory::class, 'changes', 'xl'],
            'role history of an account source' => [AccountRoleHistory::class, 'source', '2xl'],
        ];
    }

    /**
     * @param  class-string<HasTable>  $page
     */
    #[DataProvider('columnBreakpoints')]
    public function test_columns_show_from_the_width_where_they_fit(string $page, string $column, ?string $breakpoint): void
    {
        $this->assertSame($breakpoint, $this->column($page, $column)->getVisibleFrom());
    }

    /**
     * A title limited to 50 characters but kept on one line measured up to ~340 px: wrapping it
     * lets the main column narrow down to what is left.
     *
     * @return array<string, array{class-string<HasTable>, string}>
     */
    public static function wrappedColumns(): array
    {
        return [
            'events' => [ListEvents::class, 'title'],
            'guides' => [ListKnowledgeGuides::class, 'title'],
            'tags' => [ListTags::class, 'name'],
            'users' => [ListUsers::class, 'name'],
            'users public name' => [ListUsers::class, 'display_name'],
            'users email' => [ListUsers::class, 'email'],
            'users roles' => [ListUsers::class, 'roles.display_name'],
            'hero slides' => [ListHeroSlides::class, 'title'],
            'articles' => [ListArticles::class, 'title'],
            'galleries' => [ListGalleries::class, 'title'],
            'roles' => [ListRoles::class, 'display_name'],
            'bots' => [BotsPage::class, 'name'],
            'recent articles' => [RecentArticlesWidget::class, 'title'],
            'menu' => [ListMenuItems::class, 'label'],
            'menu link' => [ListMenuItems::class, self::MENU_LINK],
            'roles name' => [ListRoles::class, 'name'],
            'searches without results' => [SearchMissesWidget::class, 'query'],
            'inactive roles person' => [InactiveRolesWidget::class, 'display_name'],
            'inactive roles' => [InactiveRolesWidget::class, 'inactive_roles'],
            'mail opt-outs' => [MailOptOutWidget::class, 'label'],
            'email log recipient' => [MailStatisticsPage::class, 'recipient'],
            'email log subject' => [MailStatisticsPage::class, 'subject'],
            'email log error' => [MailStatisticsPage::class, 'error_message'],
            'privacy history' => [PrivacySettings::class, 'period'],
            'privacy history actor' => [PrivacySettings::class, 'actor_name'],
            'history of a role' => [RoleHistory::class, 'event'],
            'history of a role account' => [RoleHistory::class, 'user_id'],
            'history of a role actor' => [RoleHistory::class, 'actor_id'],
            'role history of an account' => [AccountRoleHistory::class, 'event'],
            'role history of an account role' => [AccountRoleHistory::class, 'role_name'],
            'impersonations' => [ImpersonationsAsImpersonatorRelationManager::class, 'target_id'],
        ];
    }

    /**
     * @param  class-string<HasTable>  $page
     */
    #[DataProvider('wrappedColumns')]
    public function test_the_main_column_wraps(string $page, string $column): void
    {
        $textColumn = $this->column($page, $column);
        $this->assertInstanceOf(TextColumn::class, $textColumn);

        $this->assertTrue($textColumn->canWrap());
    }

    /**
     * A long email or a name without spaces has nowhere to wrap and set the width of the table
     * (core#1226, core#1238): they break anywhere, but only past a width an ordinary one fits in.
     *
     * @return array<string, array{class-string<HasTable>, string}>
     */
    public static function columnsWithTextWithoutSpaces(): array
    {
        return [
            'users name' => [ListUsers::class, 'name'],
            'users public name' => [ListUsers::class, 'display_name'],
            'users email' => [ListUsers::class, 'email'],
            'users roles' => [ListUsers::class, 'roles.display_name'],
            'roles name' => [ListRoles::class, 'name'],
            'inactive roles names' => [InactiveRolesWidget::class, 'inactive_roles'],
            'history of a role changes' => [RoleHistory::class, 'changes'],
            'menu' => [ListMenuItems::class, 'label'],
            'menu link' => [ListMenuItems::class, self::MENU_LINK],
            'roles' => [ListRoles::class, 'display_name'],
            'bots' => [BotsPage::class, 'name'],
            'searches without results' => [SearchMissesWidget::class, 'query'],
            'inactive roles' => [InactiveRolesWidget::class, 'display_name'],
            'email log recipient' => [MailStatisticsPage::class, 'recipient'],
            'email log subject' => [MailStatisticsPage::class, 'subject'],
            'email log error' => [MailStatisticsPage::class, 'error_message'],
            'privacy history actor' => [PrivacySettings::class, 'actor_name'],
            'history of a role account' => [RoleHistory::class, 'user_id'],
            'history of a role actor' => [RoleHistory::class, 'actor_id'],
            'role history of an account role' => [AccountRoleHistory::class, 'role_name'],
            'impersonations' => [ImpersonationsAsImpersonatorRelationManager::class, 'target_id'],
        ];
    }

    /**
     * @param  class-string<HasTable>  $page
     */
    #[DataProvider('columnsWithTextWithoutSpaces')]
    public function test_texts_without_spaces_do_not_widen_the_table(string $page, string $column): void
    {
        $classes = explode(' ', (string) ($this->column($page, $column)->getExtraAttributes()['class'] ?? ''));

        $this->assertContains('[overflow-wrap:anywhere]', $classes);
        $this->assertNotEmpty(preg_grep('/^(?:sm:)?min-w-\d+$/', $classes));
    }

    /**
     * A history still says who, what and when at a glance where it has no room for every column
     * (core#1238): what loses its column goes under the main one, until the column shows.
     */
    public function test_narrow_histories_keep_who_what_and_when_in_sight(): void
    {
        $role = RoleModel::query()->create(['name' => 'tesoreria', 'display_name' => 'Tesorería <b>']);
        $holder = UserModel::factory()->create(['display_name' => 'Titular']);
        $actor = UserModel::factory()->create(['display_name' => 'Quien <i>manda</i>']);
        $entry = RoleAuditEntryModel::query()->create(['user_id' => $holder->id, 'role_id' => $role->id, 'role_name' => 'tesoreria', 'event' => 'assigned', 'actor_id' => $actor->id, 'source' => 'panel']);

        $ofRole = $this->under(RoleHistory::class, 'event', $entry, $role);
        $this->assertStringContainsString('Cuenta: Titular', $ofRole);
        $this->assertStringContainsString('Hecho por: Quien &lt;i&gt;manda&lt;/i&gt;', $ofRole);
        $this->assertStringContainsString('md:hidden', $ofRole);

        $ofAccount = $this->under(AccountRoleHistory::class, 'event', $entry, $holder);
        $this->assertStringContainsString('Rol: Tesorería &lt;b&gt;', $ofAccount);
        $this->assertStringContainsString('Hecho por: Quien &lt;i&gt;manda&lt;/i&gt;', $ofAccount);
        $this->assertStringContainsString('md:hidden', $ofAccount);
    }

    public function test_a_narrow_email_log_keeps_the_subject_and_the_date_in_sight(): void
    {
        $email = EmailLogModel::factory()->create(['subject' => 'Tu plaza <b>está</b> confirmada']);

        $under = $this->under(MailStatisticsPage::class, 'recipient', $email);

        $this->assertStringContainsString('Tu plaza &lt;b&gt;está&lt;/b&gt; confirmada', $under);
        $this->assertStringContainsString(app(TimezoneServiceInterface::class)->format($email->created_at ?? now(), 'd/m/Y H:i'), $under);
        $this->assertStringContainsString('xl:hidden', $under);
    }

    /**
     * «Ver detalles» draws the column itself, so a text the table cuts would be cut there too.
     */
    /**
     * Filament draws no description under a placeholder, so a row without recipient (its person's
     * data was erased) would lose the date below xl.
     */
    public function test_an_erased_recipient_keeps_the_subject_and_the_date_in_sight(): void
    {
        $email = EmailLogModel::factory()->create(['recipient' => '', 'subject' => 'Bienvenida', 'created_at' => '2026-12-01 10:30:00']);

        // As the cell is drawn, not what the column would say under a value
        $recipient = $this->table(MailStatisticsPage::class)->getColumn('recipient');
        $this->assertInstanceOf(TextColumn::class, $recipient);
        $html = $recipient->record($email)->toEmbeddedHtml();

        $this->assertStringContainsString('—', $html);
        $this->assertStringContainsString('Bienvenida', $html);
        $this->assertStringContainsString('01/12/2026', $html);
    }

    public function test_a_narrow_privacy_history_keeps_who_what_and_when_in_sight(): void
    {
        $actor = UserModel::factory()->create(['display_name' => 'Ana <b>']);
        $change = PrivacyRetentionChangeModel::query()->create(['period' => 'email_log', 'previous_amount' => 90, 'new_amount' => 60, 'actor_id' => $actor->id]);
        $change->forceFill(['created_at' => '2026-12-01 10:30:00'])->save();

        $html = $this->under(PrivacySettings::class, 'period', $change->refresh());

        $this->assertStringContainsString('90', $html);
        $this->assertStringContainsString('01/12/2026', $html);
        $this->assertStringContainsString('Quién: Ana &lt;b&gt;', $html);
        $this->assertStringContainsString('xl:hidden', $html);
    }

    public function test_long_texts_are_not_cut_where_they_are_read_in_full(): void
    {
        $subject = str_repeat('Asunto muy largo ', 12).'final';
        $email = EmailLogModel::factory()->failed()->create(['subject' => $subject, 'recipient' => str_repeat('larga', 9).'@example.com', 'error_message' => $subject]);

        $entries = array_column(RowDetailsAction::entries($this->table(MailStatisticsPage::class), $email), 'html', 'name');

        $this->assertStringContainsString(str_repeat('larga', 9).'@example.com', $entries['recipient']->toHtml());
        $this->assertStringContainsString('final', $entries['subject']->toHtml());
        $this->assertStringContainsString('final', $entries['error_message']->toHtml());
    }

    /**
     * What the users table hides on a narrow screen is still found by the search and sorted by.
     */
    public function test_hidden_users_columns_keep_searching_and_sorting(): void
    {
        $first = UserModel::factory()->create(['name' => 'Uno', 'display_name' => 'Zeta oculta', 'email' => 'aaa@example.com']);
        $second = UserModel::factory()->create(['name' => 'Dos', 'display_name' => 'Alfa oculta', 'email' => 'zzz@example.com']);

        Livewire::test(ListUsers::class)
            ->searchTable('oculta')
            ->sortTable('display_name')
            ->assertCanSeeTableRecords([$second, $first], inOrder: true)
            ->assertCountTableRecords(2)
            ->sortTable('email')
            ->assertCanSeeTableRecords([$first, $second], inOrder: true)
            ->searchTable('zzz@example.com')
            ->assertCanSeeTableRecords([$second])
            ->assertCountTableRecords(1);
    }

    /**
     * The media library list (its grid is a content grid of cards): one menu with «Ver detalles»
     * first, secondary columns from the width where they fit, the title wrapping and the usage
     * counter centred.
     */
    public function test_media_library_list_fits(): void
    {
        $component = Livewire::test(MediaLibraryPage::class)->callAction('toggleLayout')->instance();
        $this->assertInstanceOf(HasTable::class, $component);
        $table = $component->getTable();

        $actions = $table->getRecordActions();
        $this->assertCount(1, $actions);
        $this->assertInstanceOf(ActionGroup::class, $actions[0]);
        $this->assertSame([RowDetailsAction::NAME, 'viewDetails', 'delete'], array_keys($actions[0]->getFlatActions()));

        $breakpoints = [];
        foreach ($table->getColumns() as $column) {
            $breakpoints[$column->getName()] = $column->getVisibleFrom();
        }
        $this->assertSame([
            'thumbnail' => null,
            'title' => null,
            'origin' => 'xl',
            'bytes' => 'sm',
            'usages_count' => 'xl',
            'uploaded_at' => '2xl',
            'status' => 'sm',
        ], $breakpoints);

        $title = $table->getColumn('title');
        $this->assertInstanceOf(TextColumn::class, $title);
        $this->assertTrue($title->canWrap());
        $origin = $table->getColumn('origin');
        $this->assertInstanceOf(TextColumn::class, $origin);
        $this->assertTrue($origin->canWrap());
        $this->assertSame(Alignment::Center, $table->getColumn('usages_count')?->getAlignment());
        $this->assertSame('2xl:hidden', RowDetailsAction::hiddenFromClass($table));
    }

    /**
     * The grid shows cards (three from md, four from xl); a card opens its details and its menu has no
     * «Ver detalles», since cards hide no column.
     */
    public function test_media_library_grid_uses_cards(): void
    {
        $component = Livewire::test(MediaLibraryPage::class)->instance();
        $this->assertInstanceOf(HasTable::class, $component);
        $table = $component->getTable();

        $this->assertSame(['md' => 3, 'xl' => 4], $table->getContentGrid());
        $actions = $table->getRecordActions();
        $this->assertCount(1, $actions);
        $this->assertInstanceOf(ActionGroup::class, $actions[0]);
        $this->assertSame(['viewDetails', 'delete'], array_keys($actions[0]->getFlatActions()));
    }

    /**
     * What a column draws under its value for a record.
     *
     * @param  class-string<HasTable>  $page
     */
    private function under(string $page, string $column, Model $record, ?Model $owner = null): string
    {
        $textColumn = $this->table($page, $owner)->getColumn($column);
        $this->assertInstanceOf(TextColumn::class, $textColumn);
        $description = $textColumn->record($record)->getDescriptionBelow();
        $this->assertInstanceOf(Htmlable::class, $description);

        return $description->toHtml();
    }

    /**
     * @param  class-string<HasTable>  $page
     */
    private function table(string $page, ?Model $owner = null): Table
    {
        // The widget is only there while somebody holds a role that gives them nothing now
        if ($page === InactiveRolesWidget::class) {
            UserModel::factory()->create()->roles()->attach(RoleModel::query()->create(['name' => 'junta', 'display_name' => 'Junta', 'requires_two_factor' => true]));
        }

        // A relation manager is mounted inside the page of its record
        $parameters = is_subclass_of($page, RelationManager::class) ? [
            'ownerRecord' => $owner ?? ($page === RoleHistory::class ? RoleModel::query()->firstOrFail() : UserModel::query()->firstOrFail()),
            'pageClass' => $page === RoleHistory::class ? EditRole::class : EditUser::class,
        ] : [];
        $component = Livewire::test($page, $parameters)->instance();
        $this->assertInstanceOf(HasTable::class, $component);

        return $component->getTable();
    }

    /**
     * @param  class-string<HasTable>  $page
     */
    private function column(string $page, string $name): Column
    {
        $column = $this->table($page)->getColumn($name);
        $this->assertInstanceOf(Column::class, $column, "Column {$name} not found");

        return $column;
    }
}
