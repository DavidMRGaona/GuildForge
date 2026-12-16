<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Pages\Settings\AnalyticsSettings;
use App\Infrastructure\Authorization\CorePermissionDefinitions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Analytics\EnablesAnalytics;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

final class AnalyticsSettingsTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use EnablesAnalytics;
    use LazilyRefreshDatabase;

    public function test_it_lives_in_the_settings_cluster_with_its_own_slot(): void
    {
        $this->assertSame(SettingsCluster::class, AnalyticsSettings::getCluster());
        $this->assertSame(70, AnalyticsSettings::getNavigationSort());
        $this->assertSame('Analítica', AnalyticsSettings::getNavigationLabel());
        $this->assertStringEndsWith('/admin/configuracion/analitica', AnalyticsSettings::getUrl());
    }

    public function test_its_permission_has_no_default_role(): void
    {
        $definitions = array_values(array_filter(
            CorePermissionDefinitions::all(),
            static fn ($definition): bool => $definition->key === 'analytics.configure',
        ));

        $this->assertCount(1, $definitions);
        $this->assertSame([], $definitions[0]->defaultRoles);
    }

    public function test_it_needs_its_own_permission(): void
    {
        $this->actingAs($this->editorWithPermissions(['settings.manage']));
        $this->get(AnalyticsSettings::getUrl())->assertForbidden();

        $this->actingAs($this->editorWithPermissions(['analytics.configure']));
        $this->get(AnalyticsSettings::getUrl())->assertOk()->assertSee('Medir el uso del sitio');
    }

    public function test_it_says_when_the_installation_has_no_umami(): void
    {
        config(['analytics.script_url' => null, 'analytics.website_id' => null]);
        $this->actingAs(UserModel::factory()->admin()->create());

        $this->get(AnalyticsSettings::getUrl())->assertOk()->assertSee('UMAMI_SCRIPT_URL');
    }

    public function test_measuring_is_off_until_somebody_turns_it_on(): void
    {
        $this->installAnalytics(['analytics.heatmap_paths' => '/, /eventos']);
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(AnalyticsSettings::class)
            ->assertFormSet(['enabled' => false, 'measure_panel' => true, 'capture_errors' => true, 'heatmap_paths' => "/\n/eventos"])
            ->fillForm(['enabled' => true, 'measure_panel' => false, 'capture_errors' => false, 'heatmap_paths' => "/foro\n\n/eventos/*"])
            ->call('save')
            ->assertHasNoFormErrors();

        $configuration = app(AnalyticsConfigurationInterface::class);
        $this->assertTrue($configuration->enabled());
        $this->assertFalse($configuration->measuresPanel());
        $this->assertFalse($configuration->capturesErrors(false));
        $this->assertSame(['/foro', '/eventos/*'], app(AnalyticsSettingsServiceInterface::class)->current()->heatmapPaths);
    }

    public function test_an_empty_heatmap_list_is_kept_empty(): void
    {
        $this->installAnalytics(['analytics.heatmap_paths' => '/']);
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(AnalyticsSettings::class)
            ->fillForm(['enabled' => true, 'heatmap_paths' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([], app(AnalyticsConfigurationInterface::class)->heatmapPaths());
    }

    public function test_an_invalid_or_excluded_page_is_refused(): void
    {
        $this->installAnalytics();
        $this->actingAs(UserModel::factory()->admin()->create());

        foreach (['eventos', '/eventos?page=2', 'https://example.org/', '/perfil', '/mensajes/*', '/avisos', '/miembros/*', '/miembros/ana', '/*', '/correos/*', '/eventos/0190a8d2-7c1e-7cc4-9f3e-0123456789ab', '/partidas/123'] as $path) {
            Livewire::test(AnalyticsSettings::class)
                ->fillForm(['enabled' => true, 'heatmap_paths' => $path])
                ->call('save')
                ->assertHasFormErrors(['heatmap_paths']);
        }

        $this->assertFalse(app(AnalyticsConfigurationInterface::class)->enabled());
    }
}
