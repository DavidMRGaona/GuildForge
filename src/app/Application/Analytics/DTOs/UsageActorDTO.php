<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

use App\Domain\Analytics\Enums\UsageOrigin;

/**
 * Who a usage event is recorded for (core#943), captured from a request: plain values a job can
 * carry, so an event recorded later says what the request said. Never who the person is: a
 * pseudonym that changes every day, the audience and the page's clean address.
 *
 * Get one from UsagePublisherInterface::currentActor(), never build it: only the core makes them
 * (RequestUsageActor), and the publisher checks every value again (the pseudonym's format, a known
 * audience, a clean address) and drops the event when anything does not hold.
 */
final readonly class UsageActorDTO
{
    /** The audience of the system's own events */
    public const string SYSTEM_AUDIENCE = 'system';

    private function __construct(
        /** False: nothing recorded for it leaves (off, «do not track», impersonating) */
        public bool $measured,
        public ?string $pseudonym,
        /** `guest`, `member`, `socio`, `staff`, or `system` */
        public string $audience,
        public UsageOrigin $origin,
        /** Whether it came from the panel: its events go to the panel's website when it is measured */
        public bool $panel,
        /** The page's clean address; null: the module's fixed one */
        public ?string $url,
    ) {}

    /**
     * @internal the core's RequestUsageActor alone
     */
    public static function measured(?string $pseudonym, string $audience, UsageOrigin $origin, bool $panel, ?string $url): self
    {
        return new self(true, $pseudonym, $audience, $origin, $panel, $url);
    }

    /**
     * A request nothing may be measured for: whatever is recorded for it, later too, is dropped.
     */
    public static function untracked(): self
    {
        return new self(false, null, self::SYSTEM_AUDIENCE, UsageOrigin::System, false, null);
    }

    /**
     * The same person acting from a panel page at $url: the panel's website, origin `staff`.
     *
     * @internal the core's panel recorder alone
     */
    public function inPanel(string $url): self
    {
        return $this->measured
            ? new self(true, $this->pseudonym, $this->audience, UsageOrigin::Staff, true, $url)
            : $this;
    }

    /**
     * The system itself: no pseudonym.
     */
    public static function system(): self
    {
        return new self(true, null, self::SYSTEM_AUDIENCE, UsageOrigin::System, false, null);
    }
}
