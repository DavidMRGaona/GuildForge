<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\MenuItems;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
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

    public function test_it_says_that_it_could_not_be_checked(): void
    {
        $link = $this->link(['url' => '/aviso-legal']);
        $legalPages = Mockery::mock(LegalPageServiceInterface::class);
        $legalPages->allows('isValidSlug')->andReturnTrue();
        $legalPages->allows('getPublishedTitles')->andThrow(new RuntimeException('down'));
        $this->app->instance(LegalPageServiceInterface::class, $legalPages);

        Livewire::test(ListMenuItems::class)->assertTableColumnHasDescription('label', self::UNKNOWN, $link);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function link(array $attributes): MenuItemModel
    {
        return MenuItemModel::factory()->create([...['url' => null, 'route' => null, 'route_params' => null], ...$attributes]);
    }
}
