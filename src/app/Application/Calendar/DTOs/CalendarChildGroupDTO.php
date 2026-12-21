<?php

declare(strict_types=1);

namespace App\Application\Calendar\DTOs;

/**
 * The children of one source inside a parent of the same answer: how many,
 * named by their source («2 partidas») and with the icon it gives, if any.
 */
final readonly class CalendarChildGroupDTO
{
    public function __construct(
        public string $sourceType,
        public int $count,
        public string $label,
        public ?string $icon,
    ) {}

    /**
     * @return array{sourceType: string, count: int, label: string, icon: string|null}
     */
    public function toArray(): array
    {
        return [
            'sourceType' => $this->sourceType,
            'count' => $this->count,
            'label' => $this->label,
            'icon' => $this->icon,
        ];
    }
}
