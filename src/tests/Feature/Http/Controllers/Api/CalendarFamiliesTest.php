<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Controllers\Api;

use App\Application\Calendar\DTOs\CalendarEntryDTO;
use App\Application\Calendar\DTOs\CalendarEntryReferenceDTO;
use App\Application\Calendar\Services\CalendarSourceRegistryInterface;
use App\Domain\Calendar\Enums\CalendarSourceColor;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Calendar\FakeCalendarSource;
use Tests\Support\Calendar\FakeChildrenNamingCalendarSource;
use Tests\Support\Calendar\FakeLookupCalendarSource;
use Tests\Support\Calendar\RegistersPersonalCalendarSources;
use Tests\Support\Time\UsesUtcStorage;
use Tests\TestCase;

/**
 * Entries that hang from another one (game sessions of an event): the calendar
 * answer names each child's parent, only when the public calendar shows it, and
 * counts the children under a parent that comes in the same answer.
 */
final class CalendarFamiliesTest extends TestCase
{
    use LazilyRefreshDatabase;
    use RegistersPersonalCalendarSources;
    use UsesUtcStorage;

    private const string RANGE = 'start=2026-11-01&end=2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
    }

    public function test_a_child_names_its_parent_and_the_parent_counts_it(): void
    {
        $event = $this->publishedEvent('Winter gathering', '2026-11-21 10:00:00', '2026-11-21 15:00:00');
        $this->registerNamedChildren([
            $this->child('table-1', 'Castle trouble', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('event', $event->id)),
            $this->child('table-2', 'Snow quest', '2026-11-21 11:00:00', new CalendarEntryReferenceDTO('event', $event->id)),
        ]);

        $response = $this->getJson('/eventos/calendario?'.self::RANGE)->assertOk();

        $child = $this->entry($response, FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1');
        $this->assertSame([
            'sourceType' => 'event',
            'id' => $event->id,
            'title' => 'Winter gathering',
            'url' => '/eventos/'.$event->slug,
        ], $child['parent']);
        $this->assertSame([], $child['childGroups']);

        $parent = $this->entry($response, 'event', $event->id);
        $this->assertNull($parent['parent']);
        $this->assertSame([[
            'sourceType' => FakeChildrenNamingCalendarSource::SOURCE_TYPE,
            'count' => 2,
            'label' => '2 sessions',
            'icon' => 'dice',
        ]], $parent['childGroups']);
    }

    public function test_a_source_that_does_not_name_its_children_gets_the_generic_label(): void
    {
        $event = $this->publishedEvent('Winter gathering', '2026-11-21 10:00:00', '2026-11-21 15:00:00');
        $this->registerPlainChildren([
            $this->child('fake-1', 'Plain child', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('event', $event->id), 'fake'),
        ]);

        $parent = $this->entry($this->getJson('/eventos/calendario?'.self::RANGE), 'event', $event->id);

        $this->assertSame([[
            'sourceType' => 'fake',
            'count' => 1,
            'label' => '1 actividad',
            'icon' => null,
        ]], $parent['childGroups']);
    }

    public function test_a_source_whose_naming_fails_gets_the_generic_label(): void
    {
        $event = $this->publishedEvent('Winter gathering', '2026-11-21 10:00:00', '2026-11-21 15:00:00');
        $this->registerNamedChildren([
            $this->child('table-1', 'Castle trouble', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('event', $event->id)),
        ], failing: true);

        $response = $this->getJson('/eventos/calendario?'.self::RANGE)->assertOk();

        $group = $this->entry($response, 'event', $event->id)['childGroups'][0];
        $this->assertSame('1 actividad', $group['label']);
        $this->assertNull($group['icon']);
    }

    public function test_an_icon_that_is_not_a_plain_name_is_dropped(): void
    {
        $event = $this->publishedEvent('Winter gathering', '2026-11-21 10:00:00', '2026-11-21 15:00:00');
        $this->registerNamedChildren([
            $this->child('table-1', 'Castle trouble', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('event', $event->id)),
        ], icon: '<svg onload=alert(1)>');

        $group = $this->entry($this->getJson('/eventos/calendario?'.self::RANGE), 'event', $event->id)['childGroups'][0];

        $this->assertSame('1 session', $group['label']);
        $this->assertNull($group['icon']);
    }

    public function test_a_parent_the_public_calendar_does_not_show_is_never_named(): void
    {
        $draft = EventModel::factory()->draft()->create([
            'title' => 'Secret draft',
            'start_date' => '2026-11-21 10:00:00',
            'end_date' => '2026-11-21 15:00:00',
        ]);
        $this->registerNamedChildren([
            $this->child('table-1', 'Castle trouble', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('event', $draft->id)),
        ]);

        $response = $this->getJson('/eventos/calendario?'.self::RANGE)->assertOk();

        $this->assertNull($this->entry($response, FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1')['parent']);
        $this->assertStringNotContainsString('Secret draft', (string) $response->getContent());
    }

    public function test_a_public_parent_outside_the_range_is_named_but_counts_nothing(): void
    {
        $event = $this->publishedEvent('Long weekend', '2026-10-30 10:00:00', '2026-10-30 20:00:00');
        $this->registerNamedChildren([
            $this->child('table-1', 'Castle trouble', '2026-11-02 10:30:00', new CalendarEntryReferenceDTO('event', $event->id)),
        ]);

        $response = $this->getJson('/eventos/calendario?'.self::RANGE)->assertOk();

        $response->assertJsonCount(1);
        $this->assertSame('Long weekend', $this->entry($response, FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1')['parent']['title']);
    }

    public function test_an_unknown_or_unreadable_parent_is_left_out(): void
    {
        app()->instance(FakeLookupCalendarSource::class, new FakeLookupCalendarSource(failure: new RuntimeException('Down')));
        app(CalendarSourceRegistryInterface::class)->register(FakeLookupCalendarSource::class);
        $this->registerNamedChildren([
            $this->child('table-1', 'Unknown type', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('nobody', 'x')),
            $this->child('table-2', 'Failing lookup', '2026-11-21 11:30:00', new CalendarEntryReferenceDTO('fake-lookup', 'x')),
            $this->child('table-3', 'Unknown event', '2026-11-21 12:30:00', new CalendarEntryReferenceDTO('event', '0198f5a0-0000-7000-8000-000000000000')),
        ]);

        $response = $this->getJson('/eventos/calendario?'.self::RANGE)->assertOk();

        foreach (['table-1', 'table-2', 'table-3'] as $id) {
            $this->assertNull($this->entry($response, FakeChildrenNamingCalendarSource::SOURCE_TYPE, $id)['parent']);
        }
    }

    public function test_an_entry_never_hangs_from_itself(): void
    {
        $this->registerNamedChildren([
            $this->child('table-1', 'Loop', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO(FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1')),
        ]);

        $entry = $this->entry($this->getJson('/eventos/calendario?'.self::RANGE), FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1');

        $this->assertNull($entry['parent']);
        $this->assertSame([], $entry['childGroups']);
    }

    public function test_families_are_one_level_deep(): void
    {
        $event = $this->publishedEvent('Winter gathering', '2026-11-21 10:00:00', '2026-11-21 15:00:00');
        $this->registerNamedChildren([
            $this->child('table-1', 'Middle', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('event', $event->id)),
            $this->child('table-2', 'Grandchild', '2026-11-21 11:00:00', new CalendarEntryReferenceDTO(FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1')),
        ]);

        $response = $this->getJson('/eventos/calendario?'.self::RANGE)->assertOk();

        $middle = $this->entry($response, FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1');
        $this->assertSame($event->id, $middle['parent']['id']);
        $this->assertSame([], $middle['childGroups']);
        $this->assertNull($this->entry($response, FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-2')['parent']);
        $this->assertSame(1, $this->entry($response, 'event', $event->id)['childGroups'][0]['count']);
    }

    public function test_only_mine_names_the_parent_of_a_child_the_person_attends_alone(): void
    {
        $user = UserModel::factory()->create();
        $event = $this->publishedEvent('Winter gathering', '2026-11-21 10:00:00', '2026-11-21 15:00:00');
        $this->registerNamedChildren([
            $this->child('table-1', 'Castle trouble', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('event', $event->id)),
        ]);
        $this->registerAttendance([$user->id => [
            new CalendarEntryReferenceDTO(FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1'),
        ]]);

        $response = $this->actingAs($user)->getJson('/eventos/calendario?'.self::RANGE.'&mine=1')->assertOk();

        $response->assertJsonCount(1);
        $this->assertSame('Winter gathering', $this->entry($response, FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-1')['parent']['title']);
    }

    public function test_only_mine_counts_only_the_children_the_person_attends(): void
    {
        $user = UserModel::factory()->create();
        $event = $this->publishedEvent('Winter gathering', '2026-11-21 10:00:00', '2026-11-21 15:00:00');
        $this->registerNamedChildren([
            $this->child('table-1', 'Castle trouble', '2026-11-21 10:30:00', new CalendarEntryReferenceDTO('event', $event->id)),
            $this->child('table-2', 'Snow quest', '2026-11-21 11:00:00', new CalendarEntryReferenceDTO('event', $event->id)),
        ]);
        $this->registerAttendance([$user->id => [
            new CalendarEntryReferenceDTO('event', $event->id),
            new CalendarEntryReferenceDTO(FakeChildrenNamingCalendarSource::SOURCE_TYPE, 'table-2'),
        ]]);

        $response = $this->actingAs($user)->getJson('/eventos/calendario?'.self::RANGE.'&mine=1')->assertOk();

        $response->assertJsonCount(2);
        $this->assertSame(1, $this->entry($response, 'event', $event->id)['childGroups'][0]['count']);
    }

    private function publishedEvent(string $title, string $start, string $end): EventModel
    {
        return EventModel::factory()->published()->create([
            'title' => $title,
            'start_date' => $start,
            'end_date' => $end,
        ]);
    }

    private function child(
        string $id,
        string $title,
        string $start,
        CalendarEntryReferenceDTO $parent,
        string $sourceType = FakeChildrenNamingCalendarSource::SOURCE_TYPE,
    ): CalendarEntryDTO {
        $startsAt = new DateTimeImmutable($start);

        return new CalendarEntryDTO(
            id: $id,
            sourceType: $sourceType,
            sourceLabel: 'Children',
            color: CalendarSourceColor::Accent,
            title: $title,
            start: $startsAt,
            end: $startsAt->modify('+3 hours'),
            url: '/children/'.$id,
            parent: $parent,
        );
    }

    /**
     * @param  array<CalendarEntryDTO>  $entries
     */
    private function registerNamedChildren(array $entries, bool $failing = false, string $icon = 'dice'): void
    {
        app()->instance(FakeChildrenNamingCalendarSource::class, new FakeChildrenNamingCalendarSource($entries, $failing, $icon));
        app(CalendarSourceRegistryInterface::class)->register(FakeChildrenNamingCalendarSource::class);
    }

    /**
     * @param  array<CalendarEntryDTO>  $entries
     */
    private function registerPlainChildren(array $entries): void
    {
        app()->instance(FakeCalendarSource::class, new FakeCalendarSource($entries));
        app(CalendarSourceRegistryInterface::class)->register(FakeCalendarSource::class);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function entry(TestResponse $response, string $sourceType, string $id): array
    {
        foreach ($response->json() as $entry) {
            if ($entry['sourceType'] === $sourceType && $entry['id'] === $id) {
                return $entry;
            }
        }

        $this->fail("No {$sourceType} entry {$id} in the answer");
    }
}
