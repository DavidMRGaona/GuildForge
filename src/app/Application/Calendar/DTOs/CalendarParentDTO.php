<?php

declare(strict_types=1);

namespace App\Application\Calendar\DTOs;

/**
 * The entry another one hangs from, as the public calendar shows it: only its
 * reference, title and address travel with the child.
 */
final readonly class CalendarParentDTO
{
    public function __construct(
        public string $sourceType,
        public string $id,
        public string $title,
        public string $url,
    ) {}

    /**
     * @return array{sourceType: string, id: string, title: string, url: string}
     */
    public function toArray(): array
    {
        return [
            'sourceType' => $this->sourceType,
            'id' => $this->id,
            'title' => $this->title,
            'url' => $this->url,
        ];
    }
}
