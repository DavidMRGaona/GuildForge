<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDTO;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleStatus;
use App\Domain\Modules\ValueObjects\ModuleId;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\Modules\ValueObjects\ModuleRequirements;
use App\Domain\Modules\ValueObjects\ModuleVersion;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Filament\Analytics\PanelUsageRecorder;
use App\Filament\Pages\ModulesPage;
use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\EventResource;
use App\Filament\Resources\KnowledgeGuideResource;
use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use App\Filament\Resources\TagResource\Pages\CreateTag;
use App\Filament\Resources\TagResource\Pages\EditTag;
use App\Filament\Resources\TagResource\Pages\ListTags;
use App\Infrastructure\Analytics\Usage\SendUsageEventsJob;
use App\Infrastructure\Analytics\Usage\UsageEventBuffer;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\Support\Analytics\ExampleModule\Filament\Pages\ExampleToolsPage;
use Tests\Support\Analytics\ExampleModule\Filament\Resources\ExampleThingResource;
use Tests\Support\Analytics\ExampleModule\Filament\Resources\ExampleThingResource\Pages\ListExampleThings;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\TestCase;

/**
 * The panel's automatic usage events (core#943): every resource and page, the core's and the
 * modules', one event per completed action, never the record.
 */
final class PanelUsageEventsTest extends TestCase
{
    use EnablesAnalytics;
    use InteractsWithModulePanel;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->enableAnalytics();
        $this->actingAs(UserModel::factory()->admin()->create());
    }

    public function test_creating_a_record_from_its_page(): void
    {
        Livewire::test(CreateTag::class)->fillForm(['name' => 'Rol', 'slug' => 'rol'])->call('create')->assertHasNoFormErrors();

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('panel.tag.created', $events[0]->name);
        $this->assertSame([
            'resource' => 'tag',
            'action' => 'create',
            'module' => 'core',
            'audience' => 'staff',
            'origin' => 'staff',
        ], $events[0]->data);
        $this->assertTrue($events[0]->panel);
        $this->assertSame('/admin/tags/create', $events[0]->url);
    }

    public function test_a_panel_event_carries_the_persons_address_and_user_agent(): void
    {
        // The actor reads the application's current request, which Livewire's test keeps
        $request = $this->app->make('request');
        $request->headers->set('User-Agent', 'Agente/1.0');

        Livewire::test(CreateTag::class)->fillForm(['name' => 'Rol', 'slug' => 'rol'])->call('create')->assertHasNoFormErrors();

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertTrue($events[0]->panel);
        $this->assertSame('127.0.0.1', $events[0]->ip);
        $this->assertSame('Agente/1.0', $events[0]->userAgent);
    }

    public function test_saving_a_record_and_never_on_opening_it(): void
    {
        $tag = TagModel::factory()->create(['name' => 'Wargames']);

        $page = Livewire::test(EditTag::class, ['record' => $tag->getRouteKey()]);
        $opened = $this->events();
        $this->assertCount(0, $opened);

        $page->fillForm(['name' => 'Rol'])->call('save')->assertHasNoFormErrors();

        $events = $this->events();
        $this->assertSame(['panel.tag.updated'], array_map(static fn (UsageEventDTO $event): string => $event->name, $events));
        $this->assertSame('save', $events[0]->data['action']);
        $this->assertSame('/admin/tags/{record}/edit', $events[0]->url);
        $this->assertStringNotContainsString($tag->id, serialize($events));
        $this->assertStringNotContainsString('Rol', serialize($events));
    }

    public function test_an_invalid_form_counts_nothing(): void
    {
        Livewire::test(CreateTag::class)->fillForm(['name' => ''])->call('create')->assertHasFormErrors();

        $this->assertCount(0, $this->events());
    }

    public function test_deleting_from_a_row_and_in_bulk(): void
    {
        $tag = TagModel::factory()->create();
        Livewire::test(ListTags::class)->callTableAction(DeleteAction::class, $tag);

        $first = MenuItemModel::factory()->create(['location' => MenuLocation::Header, 'module' => 'example']);
        $second = MenuItemModel::factory()->create(['location' => MenuLocation::Header, 'module' => 'example']);
        Livewire::test(ListMenuItems::class)->callTableBulkAction(DeleteBulkAction::class, [$first, $second]);

        $events = $this->events();
        $this->assertSame(['panel.tag.deleted', 'panel.menu-item.deleted'], array_map(static fn (UsageEventDTO $event): string => $event->name, $events));
        $this->assertSame('delete', $events[1]->data['action']);
    }

    public function test_a_named_action_of_a_module_page(): void
    {
        $this->enableExampleModule();

        Livewire::test(ExampleToolsPage::class)->callAction('archiveAll')->assertSet('archived', 1);

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('panel.example-tools.action', $events[0]->name);
        $this->assertSame([
            'resource' => 'example-tools',
            'action' => 'archive-all',
            'module' => 'example',
            'audience' => 'staff',
            'origin' => 'staff',
        ], $events[0]->data);
    }

    public function test_an_action_that_halts_or_fails_validation_counts_nothing(): void
    {
        Livewire::test(ExampleToolsPage::class)
            ->callAction('stopHere')
            ->callAction('askFirst', ['reason' => ''])
            ->assertSet('archived', 0);

        $this->assertCount(0, $this->events());
    }

    public function test_nothing_is_counted_while_impersonating(): void
    {
        $admin = auth()->user();
        $this->assertInstanceOf(UserModel::class, $admin);
        $editor = UserModel::factory()->editor()->create();
        app(ImpersonationContext::class)->activate($admin, $editor, ImpersonationMode::Simulate, 'log-id');

        $tag = TagModel::factory()->create();
        Livewire::test(ListTags::class)->callTableAction(DeleteAction::class, $tag);

        $this->assertCount(0, $this->events());
    }

    public function test_nothing_is_counted_while_switched_off(): void
    {
        $this->switchAnalytics(false);

        Livewire::test(CreateTag::class)->fillForm(['name' => 'Rol', 'slug' => 'rol'])->call('create');

        $this->assertCount(0, $this->events());
    }

    public function test_creating_another_counts_once(): void
    {
        Livewire::test(CreateTag::class)->fillForm(['name' => 'Rol', 'slug' => 'rol'])->call('createAnother')->assertHasNoFormErrors();

        $this->assertSame(['panel.tag.created'], array_map(static fn (UsageEventDTO $event): string => $event->name, $this->events()));
    }

    public function test_a_repeaters_own_actions_count_nothing(): void
    {
        $page = Livewire::test(ExampleToolsPage::class);
        $items = array_keys((array) $page->get('data.items'));

        $page->callAction(TestAction::make('add')->schemaComponent('items', 'form'))
            ->callAction(TestAction::make('delete')->schemaComponent('items', 'form')->arguments(['item' => $items[0]]));

        $this->assertCount(0, $this->events());
    }

    public function test_actions_the_page_places_in_a_form_count(): void
    {
        Livewire::test(ExampleToolsPage::class)
            ->callAction(TestAction::make('sendTest')->schemaComponent('tools', 'form'))
            ->callAction(TestAction::make('lookupHost')->schemaComponent('host', 'form'))
            ->assertSet('archived', 2);

        $this->assertSame(
            [['action', 'send-test'], ['action', 'lookup-host']],
            array_map(static fn (UsageEventDTO $event): array => [explode('.', $event->name)[2], $event->data['action']], $this->events()),
        );
    }

    public function test_a_module_resource_is_counted_under_its_module(): void
    {
        $this->enableExampleModule();
        $this->registerOnAdminPanel([ExampleThingResource::class]);
        $tag = TagModel::factory()->create();

        Livewire::test(ListExampleThings::class)->callTableAction(DeleteAction::class, $tag);

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('panel.example-thing.deleted', $events[0]->name);
        $this->assertSame('example', $events[0]->data['module']);
        $this->assertSame('/admin/example-things', $events[0]->url);
    }

    public function test_an_action_whose_transaction_rolls_back_counts_nothing(): void
    {
        DB::beginTransaction();
        Livewire::test(ExampleToolsPage::class)->callAction('archiveAll')->assertSet('archived', 1);
        DB::rollBack();

        $this->assertCount(0, $this->events());
    }

    public function test_looking_as_someone_else_with_the_safety_net_counts_nothing(): void
    {
        $admin = auth()->user();
        $this->assertInstanceOf(UserModel::class, $admin);
        $editor = UserModel::factory()->editor()->create();
        app(ImpersonationContext::class)->activate($admin, $editor, ImpersonationMode::ReadOnly, 'log-id');
        $this->app->make(ImpersonationSafetyNet::class)->engage();

        Livewire::test(ExampleToolsPage::class)->callAction('archiveAll')->assertSet('archived', 0);

        $this->assertCount(0, $this->events());
    }

    public function test_panel_names_are_stable(): void
    {
        $this->assertSame('event', PanelUsageRecorder::resourceName(EventResource::class));
        $this->assertSame('knowledge-guide', PanelUsageRecorder::resourceName(KnowledgeGuideResource::class));
        $this->assertSame('photos', PanelUsageRecorder::resourceName('App\\Filament\\Resources\\GalleryResource\\RelationManagers\\PhotosRelationManager'));
        $this->assertSame('site-settings', PanelUsageRecorder::resourceName(SiteSettings::class));
        $this->assertSame('modules', PanelUsageRecorder::resourceName(ModulesPage::class));
        $this->assertSame('reset-two-factor', PanelUsageRecorder::actionName('resetTwoFactor'));
        $this->assertSame('force-delete', PanelUsageRecorder::actionName('forceDelete'));
    }

    private function enableExampleModule(): void
    {
        $module = new Module(
            id: ModuleId::generate(),
            name: ModuleName::fromString('example'),
            displayName: 'Example',
            description: '',
            version: ModuleVersion::fromString('1.0.0'),
            author: '',
            requirements: ModuleRequirements::fromArray([]),
            status: ModuleStatus::Enabled,
            namespace: 'Tests\\Support\\Analytics\\ExampleModule',
        );

        $resolver = $this->createStub(EnabledModulesResolverInterface::class);
        $resolver->method('modules')->willReturn([$module]);
        $resolver->method('names')->willReturn(['example']);
        $this->app->instance(EnabledModulesResolverInterface::class, $resolver);
    }

    /**
     * @return list<UsageEventDTO>
     */
    private function events(): array
    {
        app(UsageEventBuffer::class)->release();

        $events = [];
        foreach (Queue::pushed(SendUsageEventsJob::class) as $job) {
            array_push($events, ...$job->events);
        }

        return $events;
    }
}
