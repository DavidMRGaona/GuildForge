<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Bots\Services\BotRegistryInterface;
use App\Application\Bots\Services\BotsInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Media\UploadedImageFormats;
use App\Domain\Modules\Collections\ModuleCollection;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleStatus;
use App\Domain\Modules\ValueObjects\ModuleId;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\Modules\ValueObjects\ModuleRequirements;
use App\Domain\Modules\ValueObjects\ModuleVersion;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Pages\BotsPage;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Bots\BotRegistry;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Schema;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Bots\FakeBot;
use Tests\Support\Images\ImageFixtures;
use Tests\TestCase;

/**
 * The panel page that lists the bots and lets their name and avatar change (core#875).
 */
final class BotsPageTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private string $siteName = 'Asociación de ejemplo';

    private ?UserModel $manager = null;

    protected function setUp(): void
    {
        parent::setUp();

        $branding = Mockery::mock(SiteBrandingServiceInterface::class);
        $branding->shouldReceive('siteName')->andReturnUsing(fn (): string => $this->siteName);
        $this->app->instance(SiteBrandingServiceInterface::class, $branding);

        $registry = new BotRegistry($this->app);
        $registry->register(FakeBot::class, 'forum');
        $this->app->instance(BotRegistryInterface::class, $registry);

        $this->modules(['forum' => ModuleStatus::Enabled]);
    }

    public function test_it_sits_in_people_with_its_slug_and_order(): void
    {
        $this->assertSame(PanelNavigationGroup::People->getLabel(), BotsPage::getNavigationGroup());
        $this->assertSame('bots', BotsPage::getSlug());
        $this->assertSame(25, BotsPage::getNavigationSort());
        $this->assertSame(__('filament.bots.title'), BotsPage::getNavigationLabel());
    }

    public function test_it_opens_with_bots_manage_only(): void
    {
        $this->actingAs($this->editorWithPermissions(['bots.manage']));
        $this->assertTrue(BotsPage::canAccess());
        $this->get(BotsPage::getUrl())->assertOk();

        $this->actingAs($this->editorWithPermissions(['users.view_any', 'users.update']));
        $this->assertFalse(BotsPage::canAccess());
        $this->get(BotsPage::getUrl())->assertForbidden();
    }

    public function test_it_lists_bots_and_never_people(): void
    {
        $bot = $this->bot();
        $person = UserModel::factory()->create(['name' => 'Persona de prueba']);
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->assertCanSeeTableRecords([$bot])
            ->assertCanNotSeeTableRecords([$person, $this->manager()])
            ->assertCountTableRecords(1);
    }

    public function test_the_name_is_the_one_describe_gives(): void
    {
        $bot = $this->bot();
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->assertTableColumnStateSet('name', $this->siteName, $bot)
            ->assertSee('Publicador del foro');

        $bot->forceFill(['display_name' => 'Heraldo'])->save();

        Livewire::test(BotsPage::class)->assertTableColumnStateSet('name', 'Heraldo', $bot);
    }

    public function test_module_and_its_state(): void
    {
        $bot = $this->bot();
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->assertTableColumnStateSet('module', 'Foro', $bot)
            ->assertTableColumnStateSet('module_state', 'active', $bot)
            ->assertTableColumnStateSet('description', 'Publica avisos en el foro.', $bot);

        $this->modules(['forum' => ModuleStatus::Disabled]);
        Livewire::test(BotsPage::class)->assertTableColumnStateSet('module_state', 'disabled', $bot);

        $this->modules([]);
        Livewire::test(BotsPage::class)
            ->assertTableColumnStateSet('module_state', 'uninstalled', $bot)
            ->assertTableColumnStateSet('module', 'forum', $bot);
    }

    public function test_a_bot_its_module_no_longer_registers_keeps_its_stored_label(): void
    {
        $bot = $this->bot();
        $this->app->instance(BotRegistryInterface::class, new BotRegistry($this->app));
        $this->modules(['forum' => ModuleStatus::Disabled]);
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->assertTableColumnStateSet('name', $this->siteName, $bot)
            ->assertSee('Publicador del foro')
            ->assertTableColumnStateNotSet('description', 'Publica avisos en el foro.', $bot);
    }

    public function test_row_actions_are_details_and_edit_only(): void
    {
        $this->actingAs($this->manager());
        $component = Livewire::test(BotsPage::class)->instance();
        $this->assertInstanceOf(BotsPage::class, $component);
        $table = $component->getTable();

        $actions = $table->getRecordActions();
        $this->assertCount(1, $actions);
        $this->assertInstanceOf(ActionGroup::class, $actions[0]);
        $this->assertSame([RowDetailsAction::NAME, 'edit'], array_keys($actions[0]->getFlatActions()));
        $this->assertSame([], $table->getToolbarActions());
        $this->assertSame([], $table->getHeaderActions());
    }

    public function test_editing_sets_the_name_and_empty_goes_back_to_the_site_name(): void
    {
        $bot = $this->bot();
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->callTableAction('edit', $bot, ['display_name' => '  Heraldo  '])
            ->assertHasNoTableActionErrors()
            ->assertNotified(__('filament.bots.edit.saved'));

        $this->assertSame('Heraldo', $bot->refresh()->display_name);
        $this->assertSame('Heraldo', app(BotsInterface::class)->describe([$bot->id])[$bot->id]->name);

        Livewire::test(BotsPage::class)->callTableAction('edit', $bot, ['display_name' => '']);

        $this->assertNull($bot->refresh()->display_name);
        $this->assertSame($this->siteName, app(BotsInterface::class)->describe([$bot->id])[$bot->id]->name);
    }

    public function test_the_form_starts_with_the_stored_values(): void
    {
        $bot = $this->bot();
        $bot->forceFill(['display_name' => 'Heraldo'])->save();
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->mountTableAction('edit', $bot)
            ->assertTableActionDataSet(['display_name' => 'Heraldo']);
    }

    public function test_the_avatar_is_uploaded_to_the_bots_folder(): void
    {
        Storage::fake('images');
        $bot = $this->bot();
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->mountTableAction('edit', $bot)
            ->setTableActionData(['avatar_public_id' => [Str::uuid()->toString() => UploadedFile::fake()->image('bot.png', 64, 64)]])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $avatar = (string) $bot->refresh()->avatar_public_id;
        $this->assertMatchesRegularExpression('#^bots/\d{4}/\d{2}/[^/]+$#', $avatar);
        Storage::disk('images')->assertExists($avatar);
    }

    /**
     * core#968: avatar() sets any image again; the field must still name the formats the site cleans.
     */
    public function test_the_avatar_field_names_the_formats_the_site_cleans(): void
    {
        $bot = $this->bot();
        $this->actingAs($this->manager());

        $page = Livewire::test(BotsPage::class)->mountTableAction('edit', $bot)->instance();
        $this->assertInstanceOf(BotsPage::class, $page);
        $schema = (fn (): ?Schema => $this->getMountedActionSchema())->call($page);
        $field = $schema?->getFlatFields(withHidden: true)['avatar_public_id'] ?? null;

        $this->assertInstanceOf(FileUpload::class, $field);
        $this->assertSame(UploadedImageFormats::IMAGES, $field->getAcceptedFileTypes());
    }

    public function test_the_avatar_refuses_a_format_the_site_cannot_clean(): void
    {
        Storage::fake('images');
        $bot = $this->bot();
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->mountTableAction('edit', $bot)
            ->setTableActionData(['avatar_public_id' => [Str::uuid()->toString() => UploadedFile::fake()->createWithContent('bot.jpg', ImageFixtures::heic())]])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['avatar_public_id']);

        $this->assertNull($bot->refresh()->avatar_public_id);
    }

    public function test_the_name_is_capped_like_a_public_name(): void
    {
        $bot = $this->bot();
        $this->actingAs($this->manager());

        Livewire::test(BotsPage::class)
            ->callTableAction('edit', $bot, ['display_name' => str_repeat('a', 256)])
            ->assertHasTableActionErrors(['display_name' => 'max']);

        $this->assertNull($bot->refresh()->display_name);
    }

    public function test_editing_checks_the_permission_again_on_every_call(): void
    {
        $bot = $this->bot();
        $this->actingAs($this->manager());
        $page = Livewire::test(BotsPage::class);

        // The permission is taken away while the page is open
        $this->actingAs($this->editorWithPermissions(['users.view_any']));
        $page->assertTableActionHidden('edit', $bot);

        $this->assertNull($bot->refresh()->display_name);
    }

    public function test_editing_is_refused_while_only_looking(): void
    {
        $bot = $this->bot();
        $manager = $this->manager();
        $manager->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($manager);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $manager, ImpersonationMode::ReadOnly, 'log-id');

        Livewire::test(BotsPage::class)
            ->callTableAction('edit', $bot, ['display_name' => 'Heraldo'])
            ->assertNotified(__('filament.impersonation_read_only.refused', ['name' => 'Marta']));

        $this->assertNull($bot->refresh()->display_name);
    }

    private function manager(): UserModel
    {
        return $this->manager ??= $this->editorWithPermissions(['bots.manage']);
    }

    private function bot(): UserModel
    {
        $id = app(BotsInterface::class)->id('forum.publisher');

        return UserModel::query()->withBots()->findOrFail($id);
    }

    /**
     * @param  array<string, ModuleStatus>  $modules  installed modules by name
     */
    private function modules(array $modules): void
    {
        $collection = new ModuleCollection;
        foreach ($modules as $name => $status) {
            $collection->add(new Module(
                id: ModuleId::generate(),
                name: new ModuleName($name),
                displayName: $name === 'forum' ? 'Foro' : $name,
                description: '',
                version: ModuleVersion::fromString('1.0.0'),
                author: 'Test',
                requirements: new ModuleRequirements(null, null, [], []),
                status: $status,
            ));
        }

        $manager = $this->createStub(ModuleManagerServiceInterface::class);
        $manager->method('all')->willReturn($collection);
        $this->app->instance(ModuleManagerServiceInterface::class, $manager);
    }
}
