<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Exceptions;

use DomainException;

/**
 * Something the person tried is not allowed. The reason never says who blocked whom: a block reads
 * as any other refusal (`cannot_write`, `unavailable_people`).
 */
final class ConversationRefusedException extends DomainException
{
    /** The site does not allow free conversations */
    public const string OFF = 'off';

    /** Whoever writes has no public name */
    public const string NO_PUBLIC_NAME = 'no_public_name';

    /** The site allows only association members to open conversations, and whoever writes is not one */
    public const string MEMBERS_ONLY = 'members_only';

    /** Deactivated, anonymized or with messaging taken away */
    public const string BARRED = 'barred';

    /** Not in the conversation, or somebody in it keeps them from writing */
    public const string CANNOT_WRITE = 'cannot_write';

    /** Nobody else is left to read it */
    public const string ALONE = 'alone';

    /** Somebody chosen may not receive it (no profile the writer can see, no public name, a preference, a block…) */
    public const string UNAVAILABLE_PEOPLE = 'unavailable_people';

    /** Too few or too many people */
    public const string PARTICIPANTS = 'participants';

    /** Adding would go past MessagingRules::MAX_PARTICIPANTS */
    public const string FULL = 'full';

    /** Five new conversations within a day already */
    public const string DAILY_LIMIT = 'daily_limit';

    /** Somebody to add is already in it */
    public const string ALREADY_IN = 'already_in';

    /** Only free conversations take people or let them leave */
    public const string NOT_FREE = 'not_free';

    /** Only one's own message can be deleted, and only once */
    public const string NOT_OWN = 'not_own';

    /** The conversation is closed or its module says it no longer takes messages */
    public const string CLOSED = 'closed';

    /** The module of a context conversation is not there or failed: read-only for now (core#905) */
    public const string UNAVAILABLE = 'unavailable';

    /** The context conversation took all the messages its module allows (core#905) */
    public const string LIMIT = 'limit';

    /** Only a reader reports, and only somebody else's message that is shown (core#906) */
    public const string NOT_REPORTABLE = 'not_reportable';

    /** The person already reported the message and the report is still open (core#906) */
    public const string ALREADY_REPORTED = 'already_reported';

    /** Nobody but the writer's own side could read it (core#905: a party with no members) */
    public const string NOBODY_TO_READ = 'nobody_to_read';

    private function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
