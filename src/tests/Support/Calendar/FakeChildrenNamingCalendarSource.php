<?php

declare(strict_types=1);

namespace Tests\Support\Calendar;

use App\Application\Calendar\Contracts\CalendarEntrySourceInterface;
use App\Application\Calendar\Contracts\NamesCalendarChildren;
use App\Application\Calendar\DTOs\CalendarEntryDTO;
use App\Domain\Calendar\Enums\CalendarSourceColor;
use DateTimeImmutable;
use RuntimeException;

/**
 * Calendar source whose entries hang from another entry and that names them
 * when they are counted under it («2 sessions»). With `$failing` set, naming
 * throws, as a broken module would.
 */
final readonly class FakeChildrenNamingCalendarSource implements CalendarEntrySourceInterface, NamesCalendarChildren
{
    public const string SOURCE_TYPE = 'fake-named';

    /**
     * @param  array<CalendarEntryDTO>  $entries
     */
    public function __construct(
        private array $entries = [],
        private bool $failing = false,
        private string $icon = 'dice',
    ) {}

    public function sourceType(): string
    {
        return self::SOURCE_TYPE;
    }

    public function sourceLabel(): string
    {
        return 'Fake named source';
    }

    public function color(): CalendarSourceColor
    {
        return CalendarSourceColor::Accent;
    }

    /**
     * @return array<CalendarEntryDTO>
     */
    public function findByDateRange(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->entries;
    }

    public function childrenLabel(int $count): string
    {
        if ($this->failing) {
            throw new RuntimeException('Broken label');
        }

        return $count === 1 ? '1 session' : "{$count} sessions";
    }

    public function childrenIcon(): string
    {
        if ($this->failing) {
            throw new RuntimeException('Broken icon');
        }

        return $this->icon;
    }
}
