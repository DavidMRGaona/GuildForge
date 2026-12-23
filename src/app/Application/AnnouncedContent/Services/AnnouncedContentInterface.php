<?php

declare(strict_types=1);

namespace App\Application\AnnouncedContent\Services;

use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;

/**
 * Whether something announced earlier may still go out (core#1169): what a module that sends
 * announcements asks right before each send, never a source directly.
 *
 * It never throws and it fails closed: only `Announceable` lets the announcement out. `Withdrawn` and
 * `Missing` drop it for good; on `Failed` the sender tries again later (its queued job throws) and
 * sends nothing once its attempts are over. Those attempts need a wait between them (`backoff`).
 */
interface AnnouncedContentInterface
{
    /**
     * @param  string  $type  the `sourceType` of the event that announced it
     * @param  string  $id  the id that event carried
     * @param  string  $url  the address about to be sent
     */
    public function statusOf(string $type, string $id, string $url): AnnouncedContentStatus;
}
