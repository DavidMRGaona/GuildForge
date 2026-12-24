<?php

declare(strict_types=1);

namespace App\Application\AnnouncedContent\Contracts;

/**
 * Tells whether something a module announced can still be announced (core#1169). An announcement is
 * sent from a queue, some time after the event that carried it: a survey closed or a discussion
 * hidden meanwhile must not go out. Modules return their implementations from
 * ModuleServiceProvider::registerAnnouncedContentSources() and put the type in the event they
 * dispatch; whoever sends announcements never calls a source, it asks AnnouncedContentInterface.
 */
interface AnnouncedContentSourceInterface
{
    /**
     * `<module>.<thing>` (`forum.discussion`), always the same and starting with the module that
     * registers it.
     */
    public function type(): string;

    /**
     * Whether it can be announced now, by the rule that decided to announce it. False for an id that
     * no longer exists or could never be one, and for an address that no longer leads to it (a public
     * link renewed since). Compare its whole path, a token in it included, and never the host: the
     * site's comes from the request in one process and from the configuration in another. The same for
     * everybody: it is asked from queued jobs, so it never reads the signed-in user, the session or
     * the request.
     *
     * A failure is an exception, never false: the announcement is then tried again later.
     *
     * @param  string  $url  the address in the announcement
     */
    public function isAnnounceable(string $id, string $url): bool;
}
