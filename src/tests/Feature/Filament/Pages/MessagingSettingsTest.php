<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Pages\Settings\MessagingSettings;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

final class MessagingSettingsTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    public function test_it_lives_in_the_settings_cluster_with_its_own_slot(): void
    {
        $this->assertSame(SettingsCluster::class, MessagingSettings::getCluster());
        $this->assertSame(60, MessagingSettings::getNavigationSort());
        $this->assertSame('Mensajes privados', MessagingSettings::getNavigationLabel());
        $this->assertStringEndsWith('/admin/configuracion/mensajes-privados', MessagingSettings::getUrl());
    }

    public function test_it_needs_the_settings_permission(): void
    {
        $this->actingAs(UserModel::factory()->editor()->create());
        $this->get(MessagingSettings::getUrl())->assertForbidden();

        $this->actingAs($this->editorWithPermissions(['settings.manage']));
        $this->get(MessagingSettings::getUrl())->assertOk()->assertSee('Quién puede abrir conversaciones');
    }

    public function test_free_conversations_are_off_until_somebody_opens_them(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(MessagingSettings::class)
            ->assertFormSet(['open_to' => MessagingOpenTo::Off->value])
            ->fillForm(['open_to' => MessagingOpenTo::AssociationMembers->value])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(MessagingOpenTo::AssociationMembers, app(MessagingSettingsServiceInterface::class)->openTo());
    }

    public function test_an_unknown_value_is_refused(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(MessagingSettings::class)
            ->fillForm(['open_to' => 'everyone'])
            ->call('save')
            ->assertHasFormErrors(['open_to']);

        $this->assertSame(MessagingOpenTo::Off, app(MessagingSettingsServiceInterface::class)->openTo());
    }
}
