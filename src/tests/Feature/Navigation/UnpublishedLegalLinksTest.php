<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Application\Footer\Services\FooterLayoutServiceInterface;
use App\Application\Navigation\DTOs\MenuItemDTO;
use App\Application\Navigation\Services\MenuServiceInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Footer\ValueObjects\FooterBlock;
use App\Domain\Footer\ValueObjects\FooterColumn;
use App\Domain\Footer\ValueObjects\FooterLayout;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

/**
 * A menu link to a legal page nobody has published leads to a 404: it is shown to nobody, in any menu,
 * and comes back by itself with the page (core#1369).
 */
final class UnpublishedLegalLinksTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string NOTICE = 'legal_notice_published';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://www.example.org']);
    }

    public function test_the_link_goes_with_the_page_and_comes_back_with_it(): void
    {
        $this->link('Inicio', ['url' => '/']);
        $this->link('Aviso legal', ['route' => 'legal.show', 'route_params' => ['slug' => 'aviso-legal']]);
        $admin = UserModel::factory()->admin()->create();

        $this->publish(false);
        $this->assertSame(['Inicio'], $this->labels());
        $this->assertSame(['Inicio'], $this->labels(viewer: $admin));

        $this->publish(true);
        $this->assertSame(['Inicio', 'Aviso legal'], $this->labels());
        $this->get('/aviso-legal')->assertOk();

        $this->publish(false);
        $this->assertSame(['Inicio'], $this->labels());
        $this->get('/aviso-legal')->assertNotFound();
    }

    /**
     * What the site keeps of its privacy policy and whether its page can be opened (core#1286).
     *
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function privacyPolicies(): array
    {
        $own = [PrivacyPolicyKeys::OWN_TEXT => '<p>La nuestra.</p>'];
        $applied = [PrivacyPolicyKeys::APPLIED_TEXT => '<p>La montada.</p>'];
        $assembled = [PrivacyPolicyKeys::MODE => PrivacyPolicyMode::Assembled->value];
        $on = [PrivacyPolicyKeys::PUBLISHED => '1'];

        return [
            'assembled, with nothing applied yet' => [[...$assembled, ...$own, ...$on], false],
            'assembled and applied, not published' => [[...$assembled, ...$applied], false],
            'assembled, applied and published' => [[...$assembled, ...$applied, ...$on], true],
            'its own text, with only the assembled one written' => [[PrivacyPolicyKeys::MODE => PrivacyPolicyMode::Own->value, ...$applied, ...$on], false],
            'its own text, published' => [[...$own, ...$on], true],
        ];
    }

    /**
     * @param  array<string, string>  $stored
     */
    #[DataProvider('privacyPolicies')]
    public function test_the_link_to_the_privacy_policy_is_there_while_its_page_is(array $stored, bool $shown): void
    {
        $this->link('Inicio', ['url' => '/']);
        $this->link('Privacidad', ['route' => 'legal.show', 'route_params' => ['slug' => PrivacyPolicyKeys::SLUG]]);

        foreach ($stored as $key => $value) {
            app(SettingsServiceInterface::class)->set($key, $value);
        }

        $this->assertSame($shown ? ['Inicio', 'Privacidad'] : ['Inicio'], $this->labels());
        $this->get('/'.PrivacyPolicyKeys::SLUG)->assertStatus($shown ? 200 : 404);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function addressesOfTheNotice(): array
    {
        return [
            'relative' => ['/aviso-legal'],
            'with a slash at the end' => ['/aviso-legal/'],
            'with parameters' => ['/aviso-legal?utm_source=menu'],
            'with an anchor' => ['/aviso-legal#cookies'],
            'the whole address' => ['https://www.example.org/aviso-legal'],
            'the whole address, with everything' => ['http://WWW.example.org/aviso-legal/?a=1#b'],
            'without www' => ['https://example.org/aviso-legal'],
            'without the protocol' => ['//www.example.org/aviso-legal'],
            'the address the site is visited at' => ['http://localhost/aviso-legal'],
            'escaped' => ['/aviso%2Dlegal'],
        ];
    }

    #[DataProvider('addressesOfTheNotice')]
    public function test_an_address_written_by_hand_follows_the_page_too(string $url): void
    {
        $this->link('Aviso legal', ['url' => $url]);

        $this->publish(false);
        $this->assertSame([], $this->labels());

        $this->publish(true);
        $this->assertSame(['Aviso legal'], $this->labels());
    }

    #[TestWith(['https://www.example.com/aviso-legal'])]
    #[TestWith(['https://example.org.example.com/aviso-legal'])]
    #[TestWith(['https://wwwexample.org/aviso-legal'])]
    #[TestWith(['/articulos/aviso-legal'])]
    #[TestWith(['/aviso-legal-antiguo'])]
    #[TestWith(['/?pagina=aviso-legal'])]
    #[TestWith(['#aviso-legal'])]
    #[TestWith(['mailto:aviso-legal'])]
    #[TestWith(['http:///aviso-legal'])]
    public function test_any_other_address_stays(string $url): void
    {
        $this->publish(false);
        $this->link('Otro', ['url' => $url]);

        $this->assertSame(['Otro'], $this->labels());
    }

    public function test_every_menu_leaves_it_out(): void
    {
        $this->publish(false);

        foreach (MenuLocation::cases() as $location) {
            $this->link('Contacto', ['url' => '/contacto', 'location' => $location, 'sort_order' => 1]);
            $this->link('Aviso legal', ['url' => '/aviso-legal', 'location' => $location, 'sort_order' => 2]);

            $this->assertSame(['Contacto'], $this->labels($location));
        }

        $this->get('/')->assertInertia(fn (Assert $page): Assert => $page
            ->has('navigation.header', 1)
            ->has('navigation.footer', 1));

        app(FooterLayoutServiceInterface::class)->save(FooterLayout::of([
            new FooterColumn([new FooterBlock('core.links', 'Enlaces', ['menu' => 'footer_2'])]),
        ]));
        $this->app->forgetScopedInstances();
        $this->get('/')->assertInertia(fn (Assert $page): Assert => $page
            ->has('footer.columns.0.blocks.0.block.props.items', 1)
            ->where('footer.columns.0.blocks.0.block.props.items.0.label', 'Contacto'));
    }

    public function test_a_child_link_goes_alone_and_a_group_left_empty_goes_too(): void
    {
        $this->publish(false);
        $group = $this->link('La asociación', []);
        $this->link('Contacto', ['url' => '/contacto', 'parent_id' => $group->id]);
        $this->link('Aviso legal', ['url' => '/aviso-legal', 'parent_id' => $group->id]);
        $legal = $this->link('Legal', []);
        $this->link('Aviso legal', ['url' => '/aviso-legal', 'parent_id' => $legal->id]);

        $menu = $this->menu();

        $this->assertSame(['La asociación'], array_column($menu, 'label'));
        $this->assertSame(['Contacto'], array_column($menu[0]->children, 'label'));
    }

    /**
     * What hangs from the link can still be opened. A footer draws every entry as a link, so nothing may
     * be left there leading nowhere
     */
    public function test_in_a_footer_the_links_under_it_take_its_place(): void
    {
        $this->publish(false);
        $this->link('Inicio', ['url' => '/', 'location' => MenuLocation::Footer]);
        $parent = $this->link('Aviso legal', ['url' => '/aviso-legal', 'location' => MenuLocation::Footer]);
        $this->link('Contacto', ['url' => '/contacto', 'location' => MenuLocation::Footer, 'parent_id' => $parent->id]);
        $this->link('Eventos', ['url' => '/eventos', 'location' => MenuLocation::Footer]);

        $this->assertSame(['Inicio', 'Contacto', 'Eventos'], $this->labels(MenuLocation::Footer));

        $this->publish(true);
        $this->assertSame(['Inicio', 'Aviso legal', 'Eventos'], $this->labels(MenuLocation::Footer));
    }

    /**
     * In the header it is the button that opens them, never a link
     */
    public function test_in_the_header_it_stays_to_open_the_links_under_it(): void
    {
        $this->publish(false);
        $parent = $this->link('Aviso legal', ['url' => '/aviso-legal']);
        $this->link('Contacto', ['url' => '/contacto', 'parent_id' => $parent->id]);

        $menu = $this->menu();
        $this->assertSame(['Aviso legal'], array_column($menu, 'label'));
        $this->assertSame('#', $menu[0]->href);
        $this->assertSame(['Contacto'], array_column($menu[0]->children, 'label'));

        $this->publish(true);
        $this->assertSame('/aviso-legal', $this->menu()[0]->href);
    }

    public function test_only_these_links_go_when_it_cannot_be_checked_and_it_is_told_once_an_hour(): void
    {
        $this->link('Inicio', ['url' => '/']);
        $this->link('Aviso legal', ['url' => '/aviso-legal']);
        $this->link('Privacidad', ['url' => '/politica-de-privacidad']);
        $legalPages = Mockery::mock(LegalPageServiceInterface::class);
        $legalPages->allows('isValidSlug')->andReturnUsing(static fn (string $slug): bool => in_array($slug, ['aviso-legal', 'politica-de-privacidad'], true));
        // Asked once per request, however many links there are
        $legalPages->expects('getPublishedTitles')->times(3)->andThrow(new RuntimeException('secret detail'));
        $this->app->instance(LegalPageServiceInterface::class, $legalPages);
        $log = Log::spy();

        $this->assertSame(['Inicio'], $this->labels());
        $this->assertSame(['Inicio'], $this->labels());
        $this->travel(61)->minutes();
        $this->assertSame(['Inicio'], $this->labels());

        $log->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'legal pages')
                && $context === ['exception' => RuntimeException::class])
            ->twice();
    }

    public function test_a_menu_without_legal_links_asks_nothing(): void
    {
        $this->link('Inicio', ['url' => '/']);
        $legalPages = Mockery::mock(LegalPageServiceInterface::class);
        $legalPages->allows('isValidSlug')->andReturnFalse();
        $legalPages->shouldNotReceive('getPublishedTitles');
        $this->app->instance(LegalPageServiceInterface::class, $legalPages);

        $this->assertSame(['Inicio'], $this->labels());
    }

    private function publish(bool $published): void
    {
        app(SettingsServiceInterface::class)->set(self::NOTICE, $published ? '1' : '0');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function link(string $label, array $attributes): MenuItemModel
    {
        return MenuItemModel::factory()->create([
            'location' => MenuLocation::Header,
            'label' => $label,
            'url' => null,
            'route' => null,
            'sort_order' => MenuItemModel::query()->count(),
            ...$attributes,
        ]);
    }

    /**
     * As the next request reads it
     *
     * @return array<MenuItemDTO>
     */
    private function menu(MenuLocation $location = MenuLocation::Header, ?UserModel $viewer = null): array
    {
        $this->app->forgetScopedInstances();

        return app(MenuServiceInterface::class)->getMenu($location, $viewer);
    }

    /**
     * @return list<string>
     */
    private function labels(MenuLocation $location = MenuLocation::Header, ?UserModel $viewer = null): array
    {
        return array_values(array_map(static fn (MenuItemDTO $item): string => $item->label, $this->menu($location, $viewer)));
    }
}
