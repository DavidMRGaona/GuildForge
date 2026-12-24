<?php

declare(strict_types=1);

namespace Tests\Support\AnnouncedContent;

use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;
use App\Application\AnnouncedContent\Services\AnnouncedContentInterface;

/**
 * What a module that sends announcements asks, for its tests (core#1169): bind it as
 * AnnouncedContentInterface and say the status of each thing. As on a site, nobody answers for what
 * was never set.
 */
final class FakeAnnouncedContent implements AnnouncedContentInterface
{
    /** @var list<array{string, string, string}> type, id and address, in the order they were asked */
    public array $asked = [];

    /** @var array<string, AnnouncedContentStatus> */
    private array $statuses = [];

    public function set(string $type, string $id, AnnouncedContentStatus $status): void
    {
        $this->statuses[$type.'|'.$id] = $status;
    }

    public function statusOf(string $type, string $id, string $url): AnnouncedContentStatus
    {
        $this->asked[] = [$type, $id, $url];

        return $this->statuses[$type.'|'.$id] ?? AnnouncedContentStatus::Missing;
    }
}
