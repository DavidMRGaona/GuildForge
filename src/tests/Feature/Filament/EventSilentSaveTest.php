<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Infrastructure\EventChanges\Jobs\NotifyEventScheduleChangeJob;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «Guardar sin avisar a quien va» (core#1027): a minor change to a published event that need not
 * bother anybody. Unticked by default, for that save only.
 */
final class EventSilentSaveTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-01-02 10:00:00');
        Queue::fake([NotifyEventScheduleChangeJob::class]);
        $this->actingAs(UserModel::factory()->admin()->create());
    }

    #[Test]
    public function the_box_shows_unticked_on_a_published_event_still_to_come(): void
    {
        Livewire::test(EditEvent::class, ['record' => $this->event()->getRouteKey()])
            ->assertFormFieldIsVisible('silent_save')
            ->assertSchemaStateSet(['silent_save' => false]);
    }

    #[Test]
    public function the_box_is_hidden_on_a_draft_and_on_an_event_already_over(): void
    {
        Livewire::test(EditEvent::class, ['record' => $this->event(['is_published' => false])->getRouteKey()])
            ->assertFormFieldIsHidden('silent_save');

        $over = $this->event(['start_date' => '2026-12-01 18:00:00', 'end_date' => '2026-12-01 22:00:00']);
        Livewire::test(EditEvent::class, ['record' => $over->getRouteKey()])
            ->assertFormFieldIsHidden('silent_save');
    }

    #[Test]
    public function saving_with_the_box_ticked_announces_nothing(): void
    {
        $event = $this->event();

        Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->fillForm(['location' => 'Sala 2 del local', 'silent_save' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $event->refresh();
        $this->assertSame('Sala 2 del local', $event->location);
        $this->assertSame(1, $event->schedule_sequence);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function saving_with_the_box_unticked_announces_the_change(): void
    {
        $event = $this->event();

        Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->fillForm(['location' => 'Otro local'])
            ->call('save')
            ->assertHasNoFormErrors();

        Queue::assertPushed(NotifyEventScheduleChangeJob::class, 1);
    }

    #[Test]
    public function the_box_is_never_stored_and_comes_back_unticked(): void
    {
        $event = $this->event();

        Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()])
            ->fillForm(['location' => 'Sala 2 del local', 'silent_save' => true])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSchemaStateSet(['silent_save' => false]);

        $this->assertArrayNotHasKey('silent_save', $event->fresh()?->getAttributes() ?? []);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function event(array $attributes = []): EventModel
    {
        $event = EventModel::factory()->create([
            'is_published' => true,
            'start_date' => '2027-01-09 18:00:00',
            'end_date' => '2027-01-09 22:00:00',
            'location' => 'Local de la asociación',
            ...$attributes,
        ]);
        // The panel asks for a category
        $event->tags()->attach(TagModel::factory()->create(['name' => 'Partidas'])->id);

        return $event;
    }
}
