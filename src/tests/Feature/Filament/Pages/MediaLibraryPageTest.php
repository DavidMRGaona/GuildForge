<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Media\Contracts\ShowsMediaPreviews;
use App\Application\Media\Services\MediaCatalogInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Media\Enums\MediaDeletionRefusal;
use App\Domain\Media\Enums\MediaDeliveryType;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Pages\MediaLibraryPage;
use App\Infrastructure\Media\Jobs\SyncMediaLibraryJob;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaDeletionModel;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaFileModel;
use App\Infrastructure\Media\Persistence\Eloquent\Models\MediaUsageModel;
use App\Infrastructure\Media\Services\CloudinaryMediaFileIdResolver;
use App\Infrastructure\Media\Services\MediaIndexer;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Media\FakeConcealingUnusedMediaSource;
use Tests\Support\Media\FakeMediaSource;
use Tests\Support\Media\InMemoryMediaCatalog;
use Tests\Support\Media\MarksMediaSourcesSynced;
use Tests\TestCase;

final class MediaLibraryPageTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;
    use MarksMediaSourcesSynced;

    private InMemoryMediaCatalog $catalog;

    private MediaSourceRegistryInterface $registry;

    /** @var array<string, true> ids of the users the fake source gives an edit link */
    private array $editors = [];

    /** @var array<string, true> files the fake source reports as used right now */
    private array $usedNow = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-10 12:00:00');
        config(['media.delete_enabled' => true]);
        $this->app->instance(MediaFileIdResolverInterface::class, new CloudinaryMediaFileIdResolver('site'));
        $this->catalog = new InMemoryMediaCatalog;
        $this->app->instance(MediaCatalogInterface::class, $this->catalog);
        $this->registry = $this->app->make(MediaSourceRegistryInterface::class);
        $this->registry->clear();
        $this->registerSource();
    }

    public function test_forbidden_without_view_any(): void
    {
        $this->actingAs($this->editorWithPermissions([]));

        $this->get(MediaLibraryPage::getUrl())->assertForbidden();
    }

    public function test_ok_with_view_any(): void
    {
        $this->file('events/a');
        $this->actingAs($this->editorWithPermissions(['media.view_any']));

        $this->get(MediaLibraryPage::getUrl())
            ->assertOk()
            ->assertSee(__('filament.media_library.title'));
    }

    public function test_navigation_group_and_sort(): void
    {
        $this->assertSame('Contenido', MediaLibraryPage::getNavigationGroup());
        $this->assertSame(40, MediaLibraryPage::getNavigationSort());
        $this->assertSame('Biblioteca de medios', MediaLibraryPage::getNavigationLabel());
        $this->assertStringEndsWith('/admin/biblioteca-de-medios', MediaLibraryPage::getUrl());
    }

    public function test_grid_is_default_and_layout_toggle_switches_to_list(): void
    {
        $this->actingAs($this->viewer());

        $page = Livewire::test(MediaLibraryPage::class)->assertSet('display', 'grid');
        $this->assertNotNull($this->table($page)->getContentGrid());
        $this->assertNull($this->table($page)->getColumn('bytes')?->getVisibleFrom());

        $page->callAction('toggleLayout')->assertSet('display', 'list');
        $this->assertNull($this->table($page)->getContentGrid());
        $this->assertSame('sm', $this->table($page)->getColumn('bytes')?->getVisibleFrom());

        $page->callAction('toggleLayout')->assertSet('display', 'grid');
    }

    public function test_grid_wrapper_carries_the_scoping_class_and_list_does_not(): void
    {
        $this->file('events/a');
        $this->actingAs($this->deleter());

        $page = Livewire::test(MediaLibraryPage::class);
        $page->assertSeeHtml('media-library-grid')->assertSeeHtml('whitespace-nowrap');

        $page->callAction('toggleLayout')->assertDontSeeHtml('media-library-grid');
    }

    public function test_grid_shows_thumbnail_title_origin_and_status(): void
    {
        $file = $this->file('events/a');
        $this->usage('events/a', 'Torneo de otoño', 'record-1');
        $this->usage('events/a', 'Torneo de invierno', 'record-2');
        $this->actingAs($this->viewer());

        $page = Livewire::test(MediaLibraryPage::class);
        // The first use in alphabetical order, so it does not change between visits
        $page->assertTableColumnStateSet('title', 'Torneo de invierno +1', $file)
            ->assertTableColumnStateSet('origin', 'Eventos', $file)
            ->assertTableColumnStateSet('status', 'in_use', $file);

        $thumbnail = $this->table($page)->getColumn('thumbnail');
        $this->assertNotNull($thumbnail);
        $thumbnail->record($file);
        $url = $thumbnail->getState();
        $this->assertIsString($url);
        // A small transformed copy, never the original
        $this->assertMatchesRegularExpression('#/image/upload/[^/]*c_fill[^/]*/site/events/a$#', $url);
    }

    public function test_an_svg_is_shown_as_uploaded_in_the_grid_and_the_details(): void
    {
        $file = $this->file('events/logo');
        $file->update(['format' => 'svg']);
        $this->usage('events/logo', 'Logo', 'record-1');
        $this->actingAs($this->viewer());

        $thumbnail = $this->table(Livewire::test(MediaLibraryPage::class))->getColumn('thumbnail');
        $this->assertNotNull($thumbnail);
        $thumbnail->record($file);

        // Cloudinary refuses to rasterize some SVG files that browsers draw
        $original = 'https://res.cloudinary.com/demo/image/upload/site/events/logo';
        $this->assertSame($original, $thumbnail->getState());
        $this->assertStringContainsString('src="'.$original.'"', $this->detailsHtml($file));
    }

    public function test_a_file_without_usages_shows_its_origin_and_upload_day(): void
    {
        $file = $this->file('events/a', uploadedAt: CarbonImmutable::parse('2026-11-02 10:00:00'));
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->set('display', 'grid')
            ->assertTableColumnStateSet('title', null, $file)
            ->assertTableColumnFormattedStateSet('origin', 'Eventos · subido el 02/11/2026', $file);

        // The list has its own «Subido» column: the origin stays short so the table fits
        $this->listPage()->assertTableColumnFormattedStateSet('origin', 'Eventos', $file);
    }

    public function test_every_card_shows_its_upload_day_so_the_order_can_be_read(): void
    {
        $file = $this->file('events/a', uploadedAt: CarbonImmutable::parse('2026-11-02 10:00:00'));
        $this->usage('events/a', 'Torneo de otoño', 'record-1');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->set('display', 'grid')
            ->assertTableColumnFormattedStateSet('origin', 'Eventos · subido el 02/11/2026', $file);
    }

    public function test_grid_sort_options_are_named_in_spanish(): void
    {
        $this->actingAs($this->viewer());

        $table = $this->table(Livewire::test(MediaLibraryPage::class)->set('display', 'grid'));

        // The default order, newest upload first, is the «-» option of the sort select
        $this->assertSame('Más recientes', $table->getDefaultSortOptionLabel());
        $this->assertSame('Tamaño', $table->getColumn('bytes')?->getLabel());
        $this->assertSame('Usos', $table->getColumn('usages_count')?->getLabel());
    }

    public function test_grid_names_its_select_all_checkbox(): void
    {
        $this->file('events/a');
        $this->actingAs($this->deleter());

        // The theme shows it next to the checkbox, which it hides when no card on the page is selectable
        Livewire::test(MediaLibraryPage::class)
            ->set('display', 'grid')
            ->assertSeeHtml("--media-library-select-label: 'Seleccionar los sin usar'");
    }

    public function test_totals_are_shown_above_the_table(): void
    {
        $this->file('events/a', bytes: 1_572_864);
        $this->file('events/b', bytes: 1024);
        $this->usage('events/b', 'Torneo', 'record-1');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->assertSee(__('filament.media_library.stats.files'))
            ->assertSee('1,5 MB')
            ->assertSee(__('filament.media_library.stats.never'));
    }

    public function test_status_filter_unused_lists_only_unused(): void
    {
        $unused = $this->file('events/unused');
        $inUse = $this->file('events/in-use');
        $this->usage('events/in-use', 'Torneo', 'record-1');
        $recent = $this->file('events/recent', uploadedAt: CarbonImmutable::now()->subDay());
        $unknown = $this->file('other/unknown');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->assertCanSeeTableRecords([$unused, $inUse, $recent, $unknown])
            ->filterTable('status', 'unused')
            ->assertCanSeeTableRecords([$unused])
            ->assertCanNotSeeTableRecords([$inUse, $recent, $unknown])
            ->filterTable('status', 'unknown_origin')
            ->assertCanSeeTableRecords([$unknown])
            ->assertCanNotSeeTableRecords([$unused, $inUse, $recent]);
    }

    public function test_origin_filter_offers_visible_sources_and_unknown_origin(): void
    {
        $event = $this->file('events/a');
        $unknown = $this->file('other/b');
        $this->actingAs($this->viewer());

        $page = Livewire::test(MediaLibraryPage::class);
        $filter = $this->table($page)->getFilter('origin');
        $this->assertInstanceOf(SelectFilter::class, $filter);
        $this->assertSame(['events' => 'Eventos', 'unknown' => __('filament.media_library.unknown_origin')], $filter->getOptions());

        $page->filterTable('origin', 'events')
            ->assertCanSeeTableRecords([$event])
            ->assertCanNotSeeTableRecords([$unknown])
            ->filterTable('origin', 'unknown')
            ->assertCanSeeTableRecords([$unknown])
            ->assertCanNotSeeTableRecords([$event]);
    }

    public function test_search_by_usage_title(): void
    {
        $autumn = $this->file('events/a');
        $this->usage('events/a', 'Torneo de otoño', 'record-1');
        $winter = $this->file('events/b');
        $this->usage('events/b', 'Torneo de invierno', 'record-2');
        $folder = $this->file('events/2026/11/c');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->searchTable('DE OTO')
            ->assertCanSeeTableRecords([$autumn])
            ->assertCanNotSeeTableRecords([$winter, $folder])
            ->searchTable('2026/11')
            ->assertCanSeeTableRecords([$folder])
            ->assertCanNotSeeTableRecords([$autumn, $winter]);
    }

    public function test_hidden_folders_are_not_listed(): void
    {
        $visible = $this->file('events/a');
        $avatar = $this->file('avatars/a');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->assertCanSeeTableRecords([$visible])
            ->assertCanNotSeeTableRecords([$avatar]);
    }

    public function test_a_source_that_cannot_tell_whether_it_is_hidden_does_not_break_the_page(): void
    {
        $this->register(new class('moody', ['moody/']) extends FakeMediaSource
        {
            public function hidden(): bool
            {
                throw new \RuntimeException('cannot tell');
            }
        });
        $visible = $this->file('events/a');
        $moody = $this->file('moody/a');
        $this->actingAs($this->deleter());

        $this->get(MediaLibraryPage::getUrl())->assertOk();
        // Taken as hidden: its files are not listed, so they can never be deleted from here
        Livewire::test(MediaLibraryPage::class)
            ->assertCanSeeTableRecords([$visible])
            ->assertCanNotSeeTableRecords([$moody]);
    }

    public function test_clicking_a_record_opens_its_details(): void
    {
        $file = $this->file('events/a');
        $this->actingAs($this->viewer());

        foreach (['grid', 'list'] as $layout) {
            $page = Livewire::test(MediaLibraryPage::class)->set('display', $layout);
            $this->assertSame('viewDetails', $this->table($page)->getRecordAction($file));
            // Filament 5.12 mounts row actions through mountAction() with the table and record as context
            $this->assertMatchesRegularExpression(
                '/wire:click="mountAction\((?:&#039;|\')viewDetails(?:&#039;|\'), [^"]*\\\\u0022recordKey\\\\u0022:\\\\u0022'.preg_quote($file->id, '/').'\\\\u0022/',
                $page->call('loadTable')->html(),
            );

            $page->mountTableAction('viewDetails', $file)
                ->assertActionMounted(TestAction::make('details')->arguments(['file' => $file->id]));
        }
    }

    public function test_details_never_open_for_hidden_or_unknown_files(): void
    {
        $avatar = $this->file('avatars/a');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->mountAction(TestAction::make('details')->arguments(['file' => $avatar->id]))
            ->assertActionNotMounted(TestAction::make('details')->arguments(['file' => $avatar->id]))
            ->assertSet('mountedActions', []);
        Livewire::test(MediaLibraryPage::class)
            ->mountAction(TestAction::make('details')->arguments(['file' => 'missing']))
            ->assertActionNotMounted(TestAction::make('details')->arguments(['file' => 'missing']))
            ->assertSet('mountedActions', []);
    }

    public function test_details_show_usages_and_edit_link_only_when_allowed(): void
    {
        $file = $this->file('events/a', bytes: 2048);
        $this->usage('events/a', 'Torneo de otoño', 'record-1');
        $editor = $this->viewer();
        $this->editors[(string) $editor->id] = true;
        $this->actingAs($editor);

        $html = $this->detailsHtml($file);
        $this->assertStringContainsString('Torneo de otoño', $html);
        $this->assertStringContainsString('Imagen', $html);
        $this->assertStringContainsString('800 × 600', $html);
        $this->assertStringContainsString('2 KB', $html);
        $this->assertStringContainsString('events/', $html);
        $this->assertStringContainsString('https://panel.test/events/record-1/edit', $html);
        $this->assertStringContainsString(__('filament.media_library.details.edit'), $html);

        $this->actingAs($this->viewer());
        $html = $this->detailsHtml($file);
        $this->assertStringContainsString('Torneo de otoño', $html);
        $this->assertStringNotContainsString('https://panel.test/events/record-1/edit', $html);
        $this->assertStringNotContainsString(__('filament.media_library.details.edit'), $html);
    }

    public function test_details_offer_the_original_and_its_url(): void
    {
        $file = $this->file('events/a');
        $this->actingAs($this->viewer());

        $open = $this->footerAction($file, 'openOriginal');
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/site/events/a', $open->getUrl());
        $this->assertTrue($open->shouldOpenUrlInNewTab());
        $this->assertSame('copyUrl', $this->footerAction($file, 'copyUrl')->getName());
    }

    public function test_a_file_with_a_hidden_usage_shows_a_placeholder_instead_of_its_thumbnail(): void
    {
        $file = $this->hiddenFile();
        $this->actingAs($this->viewer());

        foreach (['grid', 'list'] as $layout) {
            $page = Livewire::test(MediaLibraryPage::class)->set('display', $layout);
            $thumbnail = $this->table($page)->getColumn('thumbnail');
            $this->assertNotNull($thumbnail);
            $thumbnail->record($file);
            $this->assertNull($thumbnail->getState(), $layout);

            $html = $page->call('loadTable')->html();
            $this->assertStringNotContainsString('res.cloudinary.com', $html, $layout);
            $this->assertStringContainsString(MediaLibraryPage::hiddenPreviewUrl(), $html, $layout);
            $this->assertStringContainsString(e(__('filament.media_library.hidden_preview.alt')), $html, $layout);
        }
    }

    public function test_a_file_of_a_source_that_does_not_show_previews_is_concealed(): void
    {
        // Hidden by default (core#837): a module that has not declared ShowsMediaPreviews shows no image
        $this->register(new FakeMediaSource('forum', ['forum/']));
        $file = $this->file('forum/post');
        MediaUsageModel::query()->create([
            'file_id' => 'forum/post',
            'source_type' => 'forum',
            'record_id' => 'post-1',
            'role' => 'Imagen',
            'title' => 'Mensaje',
        ]);
        $this->actingAs($this->viewer());

        $this->assertConcealed($file, 'forum/post');
    }

    public function test_an_unused_file_of_a_source_that_conceals_unused_files_is_concealed_and_can_be_deleted(): void
    {
        // A forum image left behind by a deleted thread may be private (core#843)
        $this->register(new FakeConcealingUnusedMediaSource('forum', ['forum/']));
        $file = $this->file('forum/orphan');
        $this->actingAs($this->viewer());

        $this->assertConcealed($file, 'forum/orphan');

        $this->actingAs($this->deleter());
        $this->listPage()
            ->callTableAction('delete', $file, ['confirmation' => true])
            ->assertHasNoTableActionErrors();
        $this->assertArrayNotHasKey('forum/orphan', $this->catalog->assets);
        $this->assertNull($file->fresh());
    }

    public function test_a_file_of_unknown_origin_is_concealed(): void
    {
        $file = $this->file('unknown/a');
        $this->actingAs($this->viewer());

        $this->assertConcealed($file, 'unknown/a');
    }

    public function test_an_unused_file_of_a_source_that_shows_previews_keeps_its_thumbnail(): void
    {
        $file = $this->file('events/unused');
        $this->actingAs($this->viewer());

        $thumbnail = $this->table(Livewire::test(MediaLibraryPage::class))->getColumn('thumbnail');
        $this->assertNotNull($thumbnail);
        $thumbnail->record($file);
        $this->assertIsString($thumbnail->getState());
        $this->assertStringContainsString('/site/events/unused', $this->detailsHtml($file));
        $this->assertSame('unused', $this->detailsAction($file)->getModalHeading());
    }

    public function test_a_private_file_is_a_private_document_without_preview_address_or_original(): void
    {
        // Its source shows previews: a private file (core#1015) is concealed all the same
        $this->catalog->addPrivate('events/0f8fad5b-d9cb-469f-a165-70867728950e');
        $file = MediaFileModel::query()->create([
            'file_id' => 'events/0f8fad5b-d9cb-469f-a165-70867728950e',
            'resource_type' => 'raw',
            'delivery_type' => MediaDeliveryType::Private,
            'folder' => 'events/',
            'bytes' => 1000,
            'uploaded_at' => CarbonImmutable::now()->subMonth(),
            'last_seen_at' => CarbonImmutable::now(),
        ]);
        $this->actingAs($this->viewer());

        $thumbnail = $this->table(Livewire::test(MediaLibraryPage::class))->getColumn('thumbnail');
        $this->assertNotNull($thumbnail);
        $thumbnail->record($file);
        $this->assertNull($thumbnail->getState());
        $this->assertSame(__('filament.media_library.private_file.alt'), $this->detailsAction($file)->getModalHeading());
        $html = $this->detailsHtml($file);
        $this->assertStringNotContainsString('res.cloudinary.com', $html);
        $this->assertStringNotContainsString('0f8fad5b', $html);
        $this->assertStringContainsString(__('filament.media_library.private_file.notice'), $html);

        $names = array_map(
            static fn (mixed $action): ?string => $action instanceof Action ? $action->getName() : null,
            $this->detailsAction($file)->getExtraModalFooterActions(),
        );
        $this->assertNotContains('openOriginal', $names);
        $this->assertNotContains('copyUrl', $names);
    }

    public function test_the_deletions_log_names_a_private_file_as_a_private_document(): void
    {
        $deleter = $this->deleter();
        MediaDeletionModel::query()->create([
            'file_id' => 'events/0f8fad5b-d9cb-469f-a165-70867728950e',
            'resource_type' => 'raw',
            'delivery_type' => MediaDeliveryType::Private,
            'folder' => 'events/',
            'source_type' => 'events',
            'outcome' => 'deleted',
            'deleted_by' => $deleter->id,
            'deleted_at' => CarbonImmutable::now()->subHour(),
        ]);
        $this->actingAs($deleter);

        $page = Livewire::test(MediaLibraryPage::class)->mountAction('deletions');
        $content = $this->mountedAction($page)->getModalContent();
        $this->assertInstanceOf(View::class, $content);
        $html = $content->render();

        $this->assertStringNotContainsString('0f8fad5b', $html);
        $this->assertStringContainsString('Documento privado', $html);
    }

    public function test_the_title_of_a_hidden_usage_is_still_the_one_its_source_gives(): void
    {
        $file = $this->hiddenFile();
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->assertTableColumnStateSet('title', 'Logro secreto +1', $file)
            ->assertTableColumnStateSet('status', 'in_use', $file);
    }

    public function test_the_details_of_a_file_with_a_hidden_usage_give_neither_its_preview_nor_its_url(): void
    {
        $file = $this->hiddenFile();
        $this->actingAs($this->viewer());

        $html = $this->detailsHtml($file);
        $this->assertStringNotContainsString('res.cloudinary.com', $html);
        $this->assertStringNotContainsString('<a href', $html);
        // Neither the heading nor the markup names the file
        $this->assertStringNotContainsString('events/secret', $html);
        $this->assertSame(__('filament.media_library.hidden_preview.alt'), $this->detailsAction($file)->getModalHeading());
        $this->assertStringContainsString(__('filament.media_library.hidden_preview.notice'), $html);
        // The uses are still listed, with the titles their source gives
        $this->assertStringContainsString('Logro secreto', $html);
        $this->assertStringContainsString('Torneo de otoño', $html);

        $names = array_map(
            static fn (mixed $action): ?string => $action instanceof Action ? $action->getName() : null,
            $this->detailsAction($file)->getExtraModalFooterActions(),
        );
        $this->assertNotContains('openOriginal', $names);
        $this->assertNotContains('copyUrl', $names);
        $this->assertContains('delete', $names);
    }

    public function test_the_row_details_of_a_file_with_a_hidden_usage_show_the_placeholder(): void
    {
        $file = $this->hiddenFile();
        $this->actingAs($this->viewer());

        $content = $this->rowAction($this->listPage(), RowDetailsAction::NAME, $file)->getModalContent();
        $this->assertInstanceOf(Htmlable::class, $content);
        $html = $content->toHtml();

        $this->assertStringNotContainsString('res.cloudinary.com', $html);
        $this->assertStringContainsString(MediaLibraryPage::hiddenPreviewUrl(), $html);
    }

    public function test_a_file_with_a_hidden_usage_cannot_be_deleted_while_it_is_used(): void
    {
        $file = $this->hiddenFile();
        $this->actingAs($this->deleter());

        $delete = $this->rowAction($this->listPage(), 'delete', $file);
        $this->assertTrue($delete->isDisabled());
        $this->assertSame(__('filament.media_library.disabled_reasons.status'), $delete->getTooltip());
    }

    public function test_files_without_hidden_usages_keep_their_thumbnail_in_the_row_details(): void
    {
        $file = $this->file('events/a');
        $this->usage('events/a', 'Torneo de otoño', 'record-1');
        $this->actingAs($this->viewer());

        $content = $this->rowAction($this->listPage(), RowDetailsAction::NAME, $file)->getModalContent();
        $this->assertInstanceOf(Htmlable::class, $content);
        $this->assertStringContainsString('/site/events/a', $content->toHtml());
    }

    public function test_next_moves_to_the_following_file_in_current_order(): void
    {
        $newest = $this->file('events/newest', bytes: 300, uploadedAt: CarbonImmutable::now()->subDays(10));
        $middle = $this->file('events/middle', bytes: 100, uploadedAt: CarbonImmutable::now()->subDays(20));
        $oldest = $this->file('events/oldest', bytes: 200, uploadedAt: CarbonImmutable::now()->subDays(30));
        $this->actingAs($this->viewer());

        // Newest first by default
        Livewire::test(MediaLibraryPage::class)
            ->callAction([TestAction::make('details')->arguments(['file' => $newest->id]), TestAction::make('next')])
            ->assertActionMounted(TestAction::make('details')->arguments(['file' => $middle->id]));

        // Smallest first: the one after the smallest is the oldest, and back
        $this->listPage()
            ->sortTable('bytes')
            ->callAction([TestAction::make('details')->arguments(['file' => $middle->id]), TestAction::make('next')])
            ->assertActionMounted(TestAction::make('details')->arguments(['file' => $oldest->id]));
        $this->listPage()
            ->sortTable('bytes')
            ->callAction([TestAction::make('details')->arguments(['file' => $oldest->id]), TestAction::make('previous')])
            ->assertActionMounted(TestAction::make('details')->arguments(['file' => $middle->id]));

        // The last one has nothing after it; the first nothing before it
        $this->assertTrue($this->footerAction($newest, 'next', $this->listPage()->sortTable('bytes'))->isDisabled());
        $this->assertFalse($this->footerAction($newest, 'previous', $this->listPage()->sortTable('bytes'))->isDisabled());
        $this->assertTrue($this->footerAction($middle, 'previous', $this->listPage()->sortTable('bytes'))->isDisabled());
    }

    public function test_delete_requires_confirmation_checkbox(): void
    {
        $file = $this->file('events/a');
        $this->actingAs($this->deleter());

        $this->listPage()
            ->callTableAction('delete', $file, ['confirmation' => false])
            ->assertHasTableActionErrors(['confirmation']);
        $this->assertArrayHasKey('events/a', $this->catalog->assets);
        $this->assertNotNull($file->fresh());

        $this->listPage()
            ->callTableAction('delete', $file, ['confirmation' => true])
            ->assertHasNoTableActionErrors()
            ->assertNotified();
        $this->assertArrayNotHasKey('events/a', $this->catalog->assets);
        $this->assertNull($file->fresh());
        $this->assertSame(1, MediaDeletionModel::query()->count());
    }

    public function test_delete_from_the_details_closes_them(): void
    {
        $file = $this->file('events/a');
        $this->actingAs($this->deleter());

        Livewire::test(MediaLibraryPage::class)
            ->callAction([TestAction::make('details')->arguments(['file' => $file->id]), TestAction::make('delete')], ['confirmation' => true])
            ->assertHasNoActionErrors()
            ->assertActionNotMounted(TestAction::make('details')->arguments(['file' => $file->id]))
            ->assertSet('mountedActions', []);

        $this->assertArrayNotHasKey('events/a', $this->catalog->assets);
    }

    public function test_a_refused_file_is_reported_with_its_reason(): void
    {
        $file = $this->file('events/a');
        // A record started using it after the library was read
        $this->usedNow['events/a'] = true;
        $this->actingAs($this->deleter());

        $this->listPage()
            ->callTableAction('delete', $file, ['confirmation' => true])
            ->assertNotified(__('filament.media_library.notifications.nothing_deleted'));

        $this->assertArrayHasKey('events/a', $this->catalog->assets);
        $this->assertNotNull($file->fresh());
    }

    public function test_a_concealed_file_is_not_named_by_its_id_when_deleting(): void
    {
        // A source without previews whose record started using the file after the library was read
        $this->register(new class('forum', ['forum/']) extends FakeMediaSource
        {
            public function usesFile(MediaFileId $file): bool
            {
                return true;
            }
        });
        $file = $this->file('forum/secret-post');
        $this->actingAs($this->deleter());

        $description = $this->rowAction($this->listPage(), 'delete', $file)->getModalDescription();
        $this->assertIsString($description);
        $this->assertStringNotContainsString('forum/secret-post', $description);
        $this->assertStringContainsString(__('filament.media_library.hidden_preview.alt'), $description);

        $lines = [
            trans_choice('filament.media_library.notifications.refused_count', 1, ['count' => 1]),
            __('filament.media_library.notifications.refused_item', [
                'file' => __('filament.media_library.hidden_preview.alt'),
                'reason' => MediaLibraryPage::refusalText(MediaDeletionRefusal::InUse),
            ]),
        ];
        $this->listPage()
            ->callTableAction('delete', $file, ['confirmation' => true])
            ->assertNotified(Notification::make()
                ->danger()
                ->title(__('filament.media_library.notifications.nothing_deleted'))
                ->body(implode('<br>', array_map(e(...), $lines))));
        $this->assertNotNull($file->fresh());
    }

    public function test_a_file_shown_in_the_library_is_still_named_by_its_id_when_deleting(): void
    {
        $file = $this->file('events/a');
        $this->actingAs($this->deleter());

        $description = $this->rowAction($this->listPage(), 'delete', $file)->getModalDescription();
        $this->assertIsString($description);
        $this->assertStringContainsString('events/a', $description);
    }

    public function test_every_refusal_has_a_text(): void
    {
        foreach (MediaDeletionRefusal::cases() as $refusal) {
            $key = 'filament.media_library.refusals.'.$refusal->value;
            $this->assertNotSame($key, __($key), "Missing text for {$refusal->value}");
        }
    }

    public function test_delete_disabled_when_switch_off(): void
    {
        config(['media.delete_enabled' => false]);
        $file = $this->file('events/a');
        $this->actingAs($this->deleter());

        $page = $this->listPage()->assertSee(__('filament.media_library.deletion_disabled.body'));

        $delete = $this->rowAction($page, 'delete', $file);
        $this->assertFalse($delete->isHidden());
        $this->assertTrue($delete->isDisabled());
        $this->assertSame(__('filament.media_library.disabled_reasons.switch_off'), $delete->getTooltip());

        $footer = $this->footerAction($file, 'delete');
        $this->assertTrue($footer->isDisabled());
        $this->assertSame(__('filament.media_library.disabled_reasons.switch_off'), $footer->getTooltip());

        $bulk = $this->table($page)->getBulkAction('deleteSelected');
        $this->assertInstanceOf(BulkAction::class, $bulk);
        $this->assertTrue($bulk->isDisabled());
    }

    public function test_switch_on_shows_no_notice(): void
    {
        $this->actingAs($this->deleter());

        Livewire::test(MediaLibraryPage::class)->assertDontSee(__('filament.media_library.deletion_disabled.body'));
    }

    public function test_a_failed_reconciliation_newer_than_the_last_success_is_warned(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set(MediaIndexer::LAST_SYNCED_KEY, '2026-11-08T03:00:00+00:00');
        $settings->set(MediaIndexer::LAST_SYNC_FAILED_KEY, '2026-11-10T03:00:00+00:00');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->assertSee(__('filament.media_library.sync_failed.title'))
            ->assertSeeHtml('data-media-sync-failed');
    }

    public function test_a_failure_without_any_success_is_warned(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set(MediaIndexer::LAST_SYNC_FAILED_KEY, '2026-11-10T03:00:00+00:00');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)->assertSeeHtml('data-media-sync-failed');
    }

    public function test_a_failure_older_than_the_last_success_is_not_warned(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set(MediaIndexer::LAST_SYNCED_KEY, '2026-11-10T03:00:00+00:00');
        $settings->set(MediaIndexer::LAST_SYNC_FAILED_KEY, '2026-11-08T03:00:00+00:00');
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)->assertDontSeeHtml('data-media-sync-failed');
    }

    public function test_no_failure_is_not_warned(): void
    {
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)->assertDontSeeHtml('data-media-sync-failed');
    }

    public function test_delete_hidden_without_permission(): void
    {
        $file = $this->file('events/a');
        $this->actingAs($this->viewer());

        $page = $this->listPage();
        $this->assertTrue($this->rowAction($page, 'delete', $file)->isHidden());
        $this->assertFalse($this->rowAction($page, 'viewDetails', $file)->isHidden());
        $bulk = $this->table($page)->getBulkAction('deleteSelected');
        $this->assertTrue(! $bulk instanceof BulkAction || $bulk->isHidden());

        // In the details it stays in sight, with the reason
        $footer = $this->footerAction($file, 'delete');
        $this->assertTrue($footer->isDisabled());
        $this->assertSame(__('filament.media_library.disabled_reasons.permission'), $footer->getTooltip());
    }

    public function test_delete_disabled_for_files_that_are_not_unused(): void
    {
        $file = $this->file('events/a');
        $this->usage('events/a', 'Torneo', 'record-1');
        $this->actingAs($this->deleter());

        $delete = $this->rowAction($this->listPage(), 'delete', $file);
        $this->assertTrue($delete->isDisabled());
        $this->assertSame(__('filament.media_library.disabled_reasons.status'), $delete->getTooltip());
        $this->assertTrue($this->footerAction($file, 'delete')->isDisabled());
    }

    public function test_bulk_only_selects_unused(): void
    {
        $unused = $this->file('events/unused', bytes: 1024);
        $other = $this->file('events/other-unused', bytes: 2048);
        $inUse = $this->file('events/in-use');
        $this->usage('events/in-use', 'Torneo', 'record-1');
        $recent = $this->file('events/recent', uploadedAt: CarbonImmutable::now()->subDay());
        $this->actingAs($this->deleter());

        foreach (['grid', 'list'] as $layout) {
            $page = Livewire::test(MediaLibraryPage::class)->set('display', $layout);
            $table = $this->table($page);
            $this->assertInstanceOf(BulkAction::class, $table->getBulkAction('deleteSelected'), "No bulk action in {$layout}");
            $this->assertTrue($table->isRecordSelectable($unused));
            $this->assertFalse($table->isRecordSelectable($inUse));
            $this->assertFalse($table->isRecordSelectable($recent));
        }

        $this->listPage()
            ->mountTableBulkAction('deleteSelected', [$unused, $other])
            ->assertMountedActionModalSee('2 archivos')
            ->assertMountedActionModalSee('3 KB');

        $this->listPage()
            ->callTableBulkAction('deleteSelected', [$unused, $other], ['confirmation' => false])
            ->assertHasTableBulkActionErrors(['confirmation']);
        $this->assertCount(4, $this->catalog->assets);

        $this->listPage()
            ->callTableBulkAction('deleteSelected', [$unused, $other, $inUse], ['confirmation' => true])
            ->assertNotified();

        $this->assertArrayNotHasKey('events/unused', $this->catalog->assets);
        $this->assertArrayNotHasKey('events/other-unused', $this->catalog->assets);
        $this->assertArrayHasKey('events/in-use', $this->catalog->assets);
    }

    public function test_selection_is_limited_to_the_current_page(): void
    {
        $this->actingAs($this->deleter());

        foreach (['grid', 'list'] as $layout) {
            $page = Livewire::test(MediaLibraryPage::class)->set('display', $layout);
            $this->assertTrue($this->table($page)->selectsCurrentPageOnly(), "Selection spans every page in {$layout}");
        }
    }

    public function test_the_bulk_dialog_states_the_limit(): void
    {
        $file = $this->file('events/unused');
        $this->actingAs($this->deleter());

        $this->listPage()
            ->mountTableBulkAction('deleteSelected', [$file])
            ->assertMountedActionModalSee('como mucho '.MediaLibraryPage::MAX_BULK_DELETE.' archivos');
    }

    public function test_a_bulk_call_above_the_limit_deletes_nothing(): void
    {
        $files = [];
        for ($i = 0; $i <= MediaLibraryPage::MAX_BULK_DELETE; $i++) {
            $files[] = $this->file(sprintf('events/unused-%02d', $i));
        }
        $this->assertCount(MediaLibraryPage::MAX_BULK_DELETE + 1, $files);
        $this->assertStringContainsString('como mucho 50 archivos', __('filament.media_library.notifications.too_many', ['max' => 50]));
        $this->actingAs($this->deleter());

        $this->listPage()
            ->callTableBulkAction('deleteSelected', $files, ['confirmation' => true])
            ->assertNotified(__('filament.media_library.notifications.too_many', ['max' => MediaLibraryPage::MAX_BULK_DELETE]));

        $this->assertCount(MediaLibraryPage::MAX_BULK_DELETE + 1, $this->catalog->assets);
        $this->assertSame(MediaLibraryPage::MAX_BULK_DELETE + 1, MediaFileModel::query()->count());
        $this->assertSame(0, MediaDeletionModel::query()->count());
    }

    public function test_a_crafted_select_all_deletes_nothing(): void
    {
        $file = $this->file('events/unused');
        $this->actingAs($this->deleter());

        // «Every record but these» is never sent by a page-only selection
        $this->listPage()
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [])
            ->callAction([TestAction::make('deleteSelected')->table()->bulk()], ['confirmation' => true])
            ->assertNotified(__('filament.media_library.notifications.too_many', ['max' => MediaLibraryPage::MAX_BULK_DELETE]));

        $this->assertArrayHasKey('events/unused', $this->catalog->assets);
        $this->assertNotNull($file->fresh());
    }

    public function test_refresh_queues_sync_job(): void
    {
        Queue::fake();
        $this->actingAs($this->viewer());

        Livewire::test(MediaLibraryPage::class)
            ->callAction('refresh')
            ->assertNotified(__('filament.media_library.notifications.refresh_queued'));

        Queue::assertPushed(SyncMediaLibraryJob::class);
    }

    public function test_deletions_visible_only_with_delete_permission(): void
    {
        $deleter = $this->deleter();
        MediaDeletionModel::query()->create([
            'file_id' => 'events/gone',
            'resource_type' => 'image',
            'folder' => 'events/',
            'source_type' => 'events',
            'bytes' => 2048,
            'width' => 800,
            'height' => 600,
            'outcome' => 'deleted',
            'deleted_by' => $deleter->id,
            'deleted_at' => CarbonImmutable::now()->subHour(),
        ]);

        $this->actingAs($this->viewer());
        Livewire::test(MediaLibraryPage::class)->assertActionHidden('deletions');

        $this->actingAs($deleter);
        $page = Livewire::test(MediaLibraryPage::class)
            ->assertActionVisible('deletions')
            ->mountAction('deletions');
        $content = $this->mountedAction($page)->getModalContent();
        $this->assertInstanceOf(View::class, $content);
        $html = $content->render();
        $this->assertStringContainsString('events/gone', $html);
        $this->assertStringContainsString($deleter->name, $html);
        $this->assertStringContainsString('Eventos', $html);
        $this->assertStringContainsString('2 KB', $html);
        // Only one row: nothing was left out
        $this->assertStringNotContainsString('Se muestran los últimos', $html);
    }

    public function test_the_deletions_log_marks_files_released_by_a_record(): void
    {
        $deleter = $this->deleter();
        MediaDeletionModel::query()->create([
            'file_id' => 'events/released',
            'resource_type' => 'image',
            'folder' => 'events/',
            'source_type' => 'events',
            'outcome' => 'deleted',
            'kind' => 'automatic',
            'deleted_by' => $deleter->id,
            'deleted_at' => CarbonImmutable::now()->subHour(),
        ]);
        MediaDeletionModel::query()->create([
            'file_id' => 'events/released-by-nobody',
            'resource_type' => 'image',
            'folder' => 'events/',
            'source_type' => 'events',
            'outcome' => 'deleted',
            'kind' => 'automatic',
            'deleted_by' => null,
            'deleted_at' => CarbonImmutable::now()->subHours(2),
        ]);
        $this->actingAs($deleter);

        $page = Livewire::test(MediaLibraryPage::class)->mountAction('deletions');
        $content = $this->mountedAction($page)->getModalContent();
        $this->assertInstanceOf(View::class, $content);
        $html = $content->render();

        $this->assertSame(2, substr_count($html, 'al quitarlo de un registro'));
        $this->assertStringContainsString('Por '.$deleter->name, $html);
        // Saved with nobody signed in (a command): it was not an account that was removed since
        $this->assertStringContainsString('Automáticamente, el', $html);
        $this->assertStringNotContainsString('una cuenta eliminada', $html);
    }

    public function test_the_deletions_log_never_names_a_file_the_library_concealed(): void
    {
        // A draft's image, say: the library did not name it, so its deletion does not either (core#841)
        $deleter = $this->deleter();
        $author = UserModel::factory()->create(['name' => 'Autora del borrador']);
        MediaDeletionModel::query()->create([
            'file_id' => 'events/proposals/2026/11/secret-draft',
            'resource_type' => 'image',
            'folder' => 'events/proposals/2026/11/',
            'source_type' => 'core.proposal-images',
            'outcome' => 'deleted',
            'kind' => 'automatic',
            'is_hidden' => true,
            // Nor who deleted it: that would tell who held the draft
            'deleted_by' => $author->id,
            'deleted_at' => CarbonImmutable::now()->subHour(),
        ]);
        MediaDeletionModel::query()->create([
            'file_id' => 'events/2026/11/visible-cover',
            'resource_type' => 'image',
            'folder' => 'events/2026/11/',
            'source_type' => 'events',
            'outcome' => 'deleted',
            'deleted_by' => $deleter->id,
            'deleted_at' => CarbonImmutable::now()->subHours(2),
        ]);
        $this->actingAs($deleter);

        $page = Livewire::test(MediaLibraryPage::class)->mountAction('deletions');
        $content = $this->mountedAction($page)->getModalContent();
        $this->assertInstanceOf(View::class, $content);
        $html = $content->render();

        $this->assertStringNotContainsString('secret-draft', $html);
        $this->assertStringNotContainsString('Autora del borrador', $html);
        $this->assertStringContainsString('Por —', $html);
        $this->assertStringContainsString('Imagen oculta', $html);
        $this->assertStringContainsString('events/2026/11/visible-cover', $html);
    }

    public function test_the_deletions_log_says_when_it_shows_only_the_latest(): void
    {
        $deleter = $this->deleter();
        for ($i = 0; $i < 101; $i++) {
            MediaDeletionModel::query()->create([
                'file_id' => sprintf('events/gone-%03d', $i),
                'resource_type' => 'image',
                'folder' => 'events/',
                'source_type' => 'events',
                'bytes' => 2048,
                'outcome' => 'deleted',
                'deleted_by' => $deleter->id,
                'deleted_at' => CarbonImmutable::now()->subMinutes($i + 1),
            ]);
        }
        $this->actingAs($deleter);

        $page = Livewire::test(MediaLibraryPage::class)->mountAction('deletions');
        $content = $this->mountedAction($page)->getModalContent();
        $this->assertInstanceOf(View::class, $content);
        $html = $content->render();

        $this->assertStringContainsString('Se muestran los últimos 100 borrados', $html);
        $this->assertStringContainsString('events/gone-000', $html);
        $this->assertStringNotContainsString('events/gone-100', $html);
    }

    public function test_the_help_action_is_the_last_header_action(): void
    {
        // The guide core.panel.media-library comes from the core catalog
        $this->artisanCommand('knowledge:sync')->assertSuccessful()->run();
        $this->actingAs($this->deleter());

        $page = Livewire::test(MediaLibraryPage::class);
        $component = $page->instance();
        $this->assertInstanceOf(MediaLibraryPage::class, $component);
        $names = array_map(
            static fn (Action $action): string => (string) $action->getName(),
            array_values(array_filter($component->getCachedHeaderActions(), static fn (mixed $action): bool => $action instanceof Action)),
        );

        $this->assertSame(['toggleLayout', 'refresh', 'deletions', 'contextualHelp'], $names);
    }

    private function registerSource(): void
    {
        $test = $this;
        $events = new class('events', ['events/']) extends FakeMediaSource implements ShowsMediaPreviews
        {
            /** @var \Closure(string, object): ?string */
            public \Closure $edit;

            /** @var \Closure(MediaFileId): bool */
            public \Closure $uses;

            public function label(): string
            {
                return 'Eventos';
            }

            public function usesFile(MediaFileId $file): bool
            {
                return ($this->uses)($file);
            }

            public function editUrl(string $recordId, object $user): ?string
            {
                return ($this->edit)($recordId, $user);
            }
        };
        $events->edit = static fn (string $recordId, object $user): ?string => $user instanceof UserModel && isset($test->editorIds()[(string) $user->id])
            ? 'https://panel.test/events/'.$recordId.'/edit'
            : null;
        $events->uses = static fn (MediaFileId $file): bool => isset($test->filesUsedNow()[$file->value]);
        $this->register($events);
        $this->register(new FakeMediaSource('avatars', ['avatars/'], hidden: true));
        config(['cloudinary.cloud_name' => 'demo', 'cloudinary.prefix' => 'site']);
    }

    private function register(MediaUsageSourceInterface $source): void
    {
        $alias = 'test.media.page.'.$source->type();
        $this->app->instance($alias, $source);
        /** @var class-string $alias */
        $this->registry->register($alias);
        $this->markMediaSourcesSynced();
    }

    /**
     * @return array<string, true>
     */
    public function editorIds(): array
    {
        return $this->editors;
    }

    /**
     * @return array<string, true>
     */
    public function filesUsedNow(): array
    {
        return $this->usedNow;
    }

    private function viewer(): UserModel
    {
        return $this->editorWithPermissions(['media.view_any']);
    }

    private function deleter(): UserModel
    {
        return $this->editorWithPermissions(['media.view_any', 'media.delete']);
    }

    /**
     * @return Testable<MediaLibraryPage>
     */
    private function listPage(): Testable
    {
        // The layout is kept in the session, so each page sets it rather than toggling it
        return Livewire::test(MediaLibraryPage::class)->set('display', 'list');
    }

    /**
     * @param  Testable<MediaLibraryPage>  $page
     */
    private function table(Testable $page): Table
    {
        return $page->instance()->getTable();
    }

    /**
     * Grouped actions cache their visibility by the record's object id: read it with the test's own record.
     *
     * @param  Testable<MediaLibraryPage>  $page
     */
    private function rowAction(Testable $page, string $name, MediaFileModel $file): Action
    {
        $action = $this->table($page)->getAction($name);
        $this->assertInstanceOf(Action::class, $action, "Row action {$name} not found");

        return $action->record($file);
    }

    /**
     * @param  Testable<MediaLibraryPage>|null  $page
     */
    private function detailsAction(MediaFileModel $file, ?Testable $page = null): Action
    {
        $page ??= Livewire::test(MediaLibraryPage::class);
        $page->mountAction(TestAction::make('details')->arguments(['file' => $file->id]));

        return $this->mountedAction($page);
    }

    private function detailsHtml(MediaFileModel $file): string
    {
        $content = $this->detailsAction($file)->getModalContent();
        $this->assertInstanceOf(Htmlable::class, $content);

        return $content->toHtml();
    }

    /**
     * @param  Testable<MediaLibraryPage>|null  $page
     */
    private function footerAction(MediaFileModel $file, string $name, ?Testable $page = null): Action
    {
        foreach ($this->detailsAction($file, $page)->getExtraModalFooterActions() as $action) {
            if ($action instanceof Action && $action->getName() === $name) {
                return $action;
            }
        }

        $this->fail("Footer action {$name} not found");
    }

    /**
     * @param  Testable<MediaLibraryPage>  $page
     */
    private function mountedAction(Testable $page): Action
    {
        $action = $page->instance()->getMountedAction();
        $this->assertInstanceOf(Action::class, $action);

        return $action;
    }

    private function file(string $id, int $bytes = 1000, ?CarbonImmutable $uploadedAt = null): MediaFileModel
    {
        $this->catalog->add($id, $bytes);

        return MediaFileModel::query()->create([
            'file_id' => $id,
            'resource_type' => 'image',
            'folder' => substr($id, 0, (int) strrpos($id, '/') + 1),
            'format' => 'jpg',
            'bytes' => $bytes,
            'width' => 800,
            'height' => 600,
            'uploaded_at' => $uploadedAt ?? CarbonImmutable::now()->subMonth(),
            'last_seen_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * No URL nor id of the file anywhere: grid, list, row details and details, with the placeholder instead.
     */
    private function assertConcealed(MediaFileModel $file, string $fileId): void
    {
        foreach (['grid', 'list'] as $layout) {
            $page = Livewire::test(MediaLibraryPage::class)->set('display', $layout);
            $thumbnail = $this->table($page)->getColumn('thumbnail');
            $this->assertNotNull($thumbnail);
            $thumbnail->record($file);
            $this->assertNull($thumbnail->getState(), $layout);

            $html = $page->call('loadTable')->html();
            $this->assertStringNotContainsString('res.cloudinary.com', $html, $layout);
            $this->assertStringContainsString(MediaLibraryPage::hiddenPreviewUrl(), $html, $layout);
        }

        $content = $this->rowAction($this->listPage(), RowDetailsAction::NAME, $file)->getModalContent();
        $this->assertInstanceOf(Htmlable::class, $content);
        $this->assertStringNotContainsString('res.cloudinary.com', $content->toHtml());

        $html = $this->detailsHtml($file);
        $this->assertStringNotContainsString('res.cloudinary.com', $html);
        $this->assertStringNotContainsString($fileId, $html);
        $this->assertStringContainsString(__('filament.media_library.hidden_preview.notice'), $html);
        $this->assertSame(__('filament.media_library.hidden_preview.alt'), $this->detailsAction($file)->getModalHeading());

        $names = array_map(
            static fn (mixed $action): ?string => $action instanceof Action ? $action->getName() : null,
            $this->detailsAction($file)->getExtraModalFooterActions(),
        );
        $this->assertNotContains('openOriginal', $names);
        $this->assertNotContains('copyUrl', $names);
    }

    /**
     * A file used twice, once by a record whose source hides it (a secret achievement).
     */
    private function hiddenFile(): MediaFileModel
    {
        $file = $this->file('events/secret');
        $this->usage('events/secret', 'Logro secreto', 'record-1', hidden: true);
        $this->usage('events/secret', 'Torneo de otoño', 'record-2');

        return $file;
    }

    private function usage(string $fileId, string $title, string $recordId, bool $hidden = false): void
    {
        MediaUsageModel::query()->create([
            'file_id' => $fileId,
            'source_type' => 'events',
            'record_id' => $recordId,
            'role' => 'Imagen',
            'title' => $title,
            'is_hidden' => $hidden,
        ]);
    }
}
