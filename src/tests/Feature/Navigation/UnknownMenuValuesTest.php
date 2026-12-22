<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Application\Footer\Services\FooterLayoutServiceInterface;
use App\Application\Navigation\Services\MenuServiceInterface;
use App\Domain\Footer\ValueObjects\FooterBlock;
use App\Domain\Footer\ValueObjects\FooterColumn;
use App\Domain\Footer\ValueObjects\FooterLayout;
use App\Domain\Navigation\Entities\MenuItem;
use App\Domain\Navigation\Enums\LinkTarget;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Domain\Navigation\Repositories\MenuItemRepositoryInterface;
use App\Domain\Navigation\ValueObjects\MenuItemId;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ValueError;

/**
 * Menu rows holding a value this version does not know (core#1035): written by a newer version before
 * going back to this one, or by hand. Only that link is lost, never the menu, and the value is kept.
 */
final class UnknownMenuValuesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_header_and_the_fixed_footer_are_drawn_without_the_link_for_everybody(): void
    {
        foreach ([MenuLocation::Header, MenuLocation::Footer] as $location) {
            $this->link('Inicio', $location, 1);
            $this->link('Personal', $location, 2, ['visibility' => 'staff']);
            $this->link('Eventos', $location, 3);
        }

        $visitors = [null, UserModel::factory()->create(), UserModel::factory()->admin()->create()];

        foreach ($visitors as $visitor) {
            $this->app->forgetScopedInstances();

            if ($visitor instanceof UserModel) {
                $this->actingAs($visitor);
            }

            $this->get('/')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
                ->has('navigation.header', 2)
                ->where('navigation.header.0.label', 'Inicio')
                ->where('navigation.header.1.label', 'Eventos')
                ->has('navigation.footer', 2)
                ->where('navigation.footer.0.label', 'Inicio')
                ->where('navigation.footer.1.label', 'Eventos'));
        }
    }

    public function test_the_links_block_of_the_configurable_footer_is_drawn_without_the_link(): void
    {
        $this->link('Inicio', MenuLocation::Footer2, 1);
        $this->link('Personal', MenuLocation::Footer2, 2, ['visibility' => 'staff']);
        app(FooterLayoutServiceInterface::class)->save(FooterLayout::of([
            new FooterColumn([new FooterBlock('core.links', 'Asociación', ['menu' => 'footer_2'])]),
        ]));

        $this->get('/')->assertOk()->assertInertia(fn (Assert $page): Assert => $page
            ->has('footer.columns.0.blocks.0.block.props.items', 1)
            ->where('footer.columns.0.blocks.0.block.props.items.0.label', 'Inicio'));
    }

    /**
     * @param  array<string, string>  $stored
     */
    #[DataProvider('hidingValues')]
    public function test_a_child_with_an_unknown_value_is_hidden_and_its_siblings_stay(array $stored): void
    {
        $parent = $this->link('Asociación', MenuLocation::Header, 1);
        $this->link('Estatutos', MenuLocation::Header, 1, ['parent_id' => $parent->id]);
        $this->link('Personal', MenuLocation::Header, 2, ['parent_id' => $parent->id, ...$stored]);

        $menu = app(MenuServiceInterface::class)->getHeaderMenu(null);

        $this->assertSame(['Estatutos'], array_map(static fn ($item): string => $item->label, $menu[0]->children));
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function hidingValues(): array
    {
        return [
            'visibility' => [['visibility' => 'staff']],
            'location' => [['location' => 'sidebar']],
        ];
    }

    public function test_a_link_with_an_unknown_target_opens_in_the_same_tab(): void
    {
        $this->link('Inicio', MenuLocation::Header, 1, ['target' => '_popup']);

        $menu = app(MenuServiceInterface::class)->getHeaderMenu(null);

        $this->assertCount(1, $menu);
        $this->assertSame('_self', $menu[0]->target);
    }

    public function test_one_warning_an_hour_names_every_affected_link_by_its_id_only(): void
    {
        $header = $this->link('Personal', MenuLocation::Header, 1, ['visibility' => 'staff']);
        $footer = $this->link('Equipo', MenuLocation::Footer, 2, ['visibility' => 'staff', 'target' => '_popup']);
        $this->link('Inicio', MenuLocation::Header, 3);
        $log = Log::spy();

        foreach ([MenuLocation::Header, MenuLocation::Footer, MenuLocation::Header] as $location) {
            $this->app->forgetScopedInstances();
            app(MenuServiceInterface::class)->getMenu($location, null);
        }

        $log->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context): bool => $context === ['links' => [
                ['id' => $header->id, 'module' => null, 'columns' => ['visibility']],
                ['id' => $footer->id, 'module' => null, 'columns' => ['target', 'visibility']],
            ]])
            ->once();

        $this->travel(61)->minutes();
        $this->app->forgetScopedInstances();
        app(MenuServiceInterface::class)->getHeaderMenu(null);

        $log->shouldHaveReceived('warning')->twice();
    }

    /**
     * @param  'location'|'target'|'visibility'  $column
     */
    #[DataProvider('unknownValues')]
    public function test_reading_and_saving_the_model_keeps_the_stored_value(string $column, string $value): void
    {
        $id = $this->link('Personal', MenuLocation::Header, 1, [$column => $value])->id;
        $model = MenuItemModel::query()->findOrFail($id);

        $this->assertNull($model->{$column});
        $this->assertNull(data_get($model->toArray(), $column, 'missing'));
        $this->assertFalse($model->isDirty());

        $model->update(['label' => 'Otro', 'sort_order' => 9, 'is_active' => false]);

        $this->assertSame([$value, 'Otro', 9], $this->stored($id, $column));
    }

    /**
     * @param  'location'|'target'|'visibility'  $column
     */
    #[DataProvider('unknownValues')]
    public function test_saving_through_the_repository_keeps_the_stored_value(string $column, string $value): void
    {
        $id = $this->link('Personal', MenuLocation::Header, 1, [$column => $value])->id;
        $repository = app(MenuItemRepositoryInterface::class);
        $item = $repository->findById(new MenuItemId($id));

        $this->assertInstanceOf(MenuItem::class, $item);
        $this->assertSame([$column], $item->unknownValues());
        $this->assertCount(1, $repository->all());

        $repository->save(new MenuItem(
            id: $item->id(),
            location: $item->location(),
            parentId: $item->parentId(),
            label: 'Equipo',
            url: $item->url(),
            route: $item->route(),
            routeParams: $item->routeParams(),
            icon: $item->icon(),
            target: $item->target(),
            visibility: $item->visibility(),
            permissions: $item->permissions(),
            sortOrder: 9,
            isActive: $item->isActive(),
            module: $item->module(),
        ));

        $this->assertSame([$value, 'Equipo', 9], $this->stored($id, $column));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unknownValues(): array
    {
        return [
            'visibility' => ['visibility', 'staff'],
            'location' => ['location', 'sidebar'],
            'target' => ['target', '_popup'],
        ];
    }

    public function test_a_new_link_is_never_stored_without_a_known_visibility(): void
    {
        // The column defaults to «public»: leaving it out would show the link to everybody
        $item = new MenuItem(
            id: MenuItemId::generate(),
            location: MenuLocation::Header,
            parentId: null,
            label: 'Personal',
            url: '/personal',
            route: null,
            routeParams: [],
            icon: null,
            target: LinkTarget::Self,
            visibility: null,
            permissions: [],
            sortOrder: 1,
            isActive: true,
            module: null,
        );

        try {
            app(MenuItemRepositoryInterface::class)->save($item);
            $this->fail('The link was stored');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, MenuItemModel::query()->count());
        }
    }

    public function test_the_model_still_refuses_to_write_a_made_up_value(): void
    {
        $model = $this->link('Inicio', MenuLocation::Header, 1);

        $this->assertSame(MenuVisibility::Public, $model->visibility);
        $this->assertSame('public', data_get($model->toArray(), 'visibility'));

        $this->expectException(ValueError::class);
        $model->update(['visibility' => 'staff']);
    }

    /**
     * @param  array<string, string>  $stored  Values written straight to the table
     */
    private function link(string $label, MenuLocation $location, int $order, array $stored = []): MenuItemModel
    {
        $item = MenuItemModel::factory()->create([
            'label' => $label,
            'location' => $location,
            'url' => '/',
            'route' => null,
            'sort_order' => $order,
        ]);

        if ($stored !== []) {
            DB::table('menu_items')->where('id', $item->id)->update($stored);
        }

        return $item;
    }

    /**
     * @return array{string, string, int}
     */
    private function stored(string $id, string $column): array
    {
        $row = (array) DB::table('menu_items')->where('id', $id)->first([$column, 'label', 'sort_order']);

        return [$row[$column], $row['label'], (int) $row['sort_order']];
    }
}
