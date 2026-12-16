<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Profiles\DTOs\ProfileLayoutOptionDTO;
use App\Application\Profiles\Services\ProfileLayoutOptionsInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\TestCase;

/**
 * Saving the public profile counts how many parts changed, never which ones nor what they hold (core#945).
 */
final class CoreProfileUsageEventsTest extends TestCase
{
    use InteractsWithUsageEvents;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-15 10:00:00', 'UTC'));
    }

    public function test_a_save_counts_once_with_the_number_of_parts_changed(): void
    {
        $usage = $this->fakeUsageEvents();
        $owner = $this->owner();

        $this->actingAs($owner)->put('/miembros/ana-prueba', $this->payload([
            'handle' => 'ana-rol',
            'visibility' => 'public',
            'bio' => 'Juego a rol desde 1998.',
        ]))->assertRedirect('/miembros/ana-rol');

        // address, visibility and «Sobre mí»
        $usage->assertRecorded('core.profile.updated', ['sections_changed_bucket' => '2-5']);
        $usage->assertNothingUndeclared();
    }

    public function test_a_save_without_changes_counts_nothing(): void
    {
        $usage = $this->fakeUsageEvents();
        $owner = $this->owner();

        $this->actingAs($owner)->put('/miembros/ana-prueba', $this->payload())->assertRedirect();

        $usage->assertNothingRecorded();
    }

    public function test_switching_a_section_off_counts_as_one_part(): void
    {
        $usage = $this->fakeUsageEvents();
        $owner = $this->owner();

        $this->actingAs($owner)->put('/miembros/ana-prueba', $this->payload(['sections' => [['key' => 'core.about', 'enabled' => false]]]))->assertRedirect();
        $usage->assertRecorded('core.profile.updated', ['sections_changed_bucket' => '1']);

        // Saved again as it is: nothing changed, nothing recorded
        $this->actingAs($owner)->put('/miembros/ana-prueba', $this->payload(['sections' => [['key' => 'core.about', 'enabled' => false]]]))->assertRedirect();
        $usage->assertRecorded('core.profile.updated', null, 1);
    }

    public function test_reordering_without_a_stored_layout_is_compared_with_the_default_order(): void
    {
        $this->app->instance(ProfileLayoutOptionsInterface::class, new class implements ProfileLayoutOptionsInterface
        {
            public function sections(): array
            {
                return [
                    new ProfileLayoutOptionDTO('core.about', 'A', 'a', true),
                    new ProfileLayoutOptionDTO('test.second', 'B', 'b', true),
                ];
            }

            public function stats(): array
            {
                return [];
            }
        });
        $usage = $this->fakeUsageEvents();
        $owner = $this->owner();

        // The default order saved as it is: nothing
        $this->actingAs($owner)->put('/miembros/ana-prueba', $this->payload(['sections' => [['key' => 'core.about', 'enabled' => true], ['key' => 'test.second', 'enabled' => true]]]))->assertRedirect();
        $usage->assertNothingRecorded();

        // Swapped: one part
        $this->actingAs($owner)->put('/miembros/ana-prueba', $this->payload(['sections' => [['key' => 'test.second', 'enabled' => true], ['key' => 'core.about', 'enabled' => true]]]))->assertRedirect();
        $usage->assertRecorded('core.profile.updated', ['sections_changed_bucket' => '1']);
    }

    public function test_a_refused_save_counts_nothing(): void
    {
        $usage = $this->fakeUsageEvents();
        $owner = $this->owner();
        $this->owner(['display_name' => 'Berta Prueba']);

        // An address somebody else holds, a stranger's profile and a guest
        $this->actingAs($owner)->put('/miembros/ana-prueba', $this->payload(['handle' => 'berta-prueba', 'bio' => 'Algo']))->assertSessionHasErrors();
        $this->actingAs($owner)->put('/miembros/berta-prueba', $this->payload(['bio' => 'Intruso']))->assertNotFound();
        auth()->logout();
        $this->put('/miembros/ana-prueba', $this->payload(['bio' => 'Intruso']))->assertRedirect(route('login'));

        $usage->assertNothingRecorded();
        $this->assertNull(UserProfileModel::query()->findOrFail($owner->id)->bio);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function owner(array $attributes = []): UserModel
    {
        return UserModel::factory()->create(['name' => 'Nombre de cuenta', 'display_name' => 'Ana Prueba', ...$attributes]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'handle' => 'ana-prueba',
            'visibility' => 'members',
            'bio' => null,
            'show_membership' => false,
            'sections' => [['key' => 'core.about', 'enabled' => true]],
            'stats' => [],
            ...$overrides,
        ];
    }
}
