<?php

declare(strict_types=1);

namespace App\Application\Mail\Services;

/**
 * Muting a thing from the link of a mail (core#1206). The link carries the title the thing had
 * when the mail was sent, which may name somebody whose data was erased since, so it is not even
 * taken here: what is stored is the title the person can read now, or none.
 *
 * Apart from MailSubjectMuteServiceInterface, for callers that have just read the thing, so test
 * doubles of that one keep working.
 */
interface MailSubjectLinkMuteInterface
{
    /**
     * A title that cannot be read never stops the mute: the thing is muted without one. Muting
     * again replaces a title stored before. Anything but an account stores nothing.
     *
     * @param  string|null  $typeLabel  Translation key of the kind of thing, as MailSubjectDTO accepts it.
     */
    public function mute(object $user, string $type, string $id, ?string $typeLabel): void;
}
