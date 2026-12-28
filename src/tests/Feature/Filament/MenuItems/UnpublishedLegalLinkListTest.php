<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\MenuItems;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * The list of the menu says why an active link is not on the site (core#1369)
 */
final class UnpublishedLegalLinkListTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string UNPUBLISHED = 'El enlace no sale en la web: su página no está publicada';

    private const string UNKNOWN = 'El enlace no sale en la web: no se ha podido comprobar si su página está publicada';

    private const string OPENS = 'En la web no lleva a su página, que no está publicada, pero abre los enlaces de debajo';

    private const string OPENS_UNKNOWN = 'En la web no lleva a su página, porque no se ha podido comprobar si está publicada, pero abre los enlaces de debajo';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(UserModel::factory()->admin()->create());
    }

    public function test_it_says_so_while_the_page_is_not_published(): void
    {
        $page = $this->link(['route' => 'legal.show', 'route_params' => ['slug' => 'aviso-legal']]);
        $child = $this->link(['url' => '/aviso-legal', 'parent_id' => $page->id]);
        $other = $this->link(['url' => '/eventos']);
        $off = $this->link(['url' => '/aviso-legal', 'is_active' => false]);

        Livewire::test(ListMenuItems::class)
            ->assertTableColumnHasDescription('label', self::UNPUBLISHED, $page)
            ->assertTableColumnHasDescription('label', "↳ Submenú de {$page->label}. ".self::UNPUBLISHED, $child)
            ->assertTableColumnHasDescription('label', '', $other)
            ->assertTableColumnHasDescription('label', '', $off)
            ->assertSee(self::UNPUBLISHED);

        app(SettingsServiceInterface::class)->set('legal_notice_published', '1');
        $this->app->forgetScopedInstances();

        Livewire::test(ListMenuItems::class)->assertDontSee(self::UNPUBLISHED);
    }

    public function test_in_the_header_it_says_that_it_still_opens_the_links_under_it(): void
    {
        $header = $this->link(['url' => '/aviso-legal', 'location' => MenuLocation::Header]);
        $this->link(['url' => '/contacto', 'location' => MenuLocation::Header, 'parent_id' => $header->id]);
        $footer = $this->link(['url' => '/aviso-legal', 'location' => MenuLocation::Footer]);
        $this->link(['url' => '/contacto', 'location' => MenuLocation::Footer, 'parent_id' => $footer->id]);

        Livewire::test(ListMenuItems::class, ['activeTab' => MenuLocation::Header->value])
            ->assertTableColumnHasDescription('label', self::OPENS, $header);
        // A footer has no button to open them
        Livewire::test(ListMenuItems::class, ['activeTab' => MenuLocation::Footer->value])
            ->assertTableColumnHasDescription('label', self::UNPUBLISHED, $footer);
    }

    public function test_a_header_link_with_nothing_to_open_is_not_on_the_site(): void
    {
        $header = $this->link(['url' => '/aviso-legal', 'location' => MenuLocation::Header]);
        $this->link(['url' => '/contacto', 'location' => MenuLocation::Header, 'parent_id' => $header->id, 'is_active' => false]);
        $this->link(['url' => '/politica-de-privacidad', 'location' => MenuLocation::Header, 'parent_id' => $header->id]);

        Livewire::test(ListMenuItems::class, ['activeTab' => MenuLocation::Header->value])
            ->assertTableColumnHasDescription('label', self::UNPUBLISHED, $header);
    }

    public function test_it_says_that_it_could_not_be_checked(): void
    {
        $link = $this->link(['url' => '/aviso-legal', 'location' => MenuLocation::Header]);
        $parent = $this->link(['url' => '/aviso-legal', 'location' => MenuLocation::Header]);
        $this->link(['url' => '/contacto', 'location' => MenuLocation::Header, 'parent_id' => $parent->id]);
        $legalPages = Mockery::mock(LegalPageServiceInterface::class);
        $legalPages->allows('isValidSlug')->andReturnUsing(static fn (string $slug): bool => $slug === 'aviso-legal');
        $legalPages->allows('getPublishedTitles')->andThrow(new RuntimeException('down'));
        $this->app->instance(LegalPageServiceInterface::class, $legalPages);

        Livewire::test(ListMenuItems::class, ['activeTab' => MenuLocation::Header->value])
            ->assertTableColumnHasDescription('label', self::UNKNOWN, $link)
            ->assertTableColumnHasDescription('label', self::OPENS_UNKNOWN, $parent);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function link(array $attributes): MenuItemModel
    {
        return MenuItemModel::factory()->create([...['url' => null, 'route' => null, 'route_params' => null], ...$attributes]);
    }
}
