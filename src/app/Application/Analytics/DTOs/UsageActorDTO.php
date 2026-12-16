<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

use App\Domain\Analytics\Enums\UsageOrigin;

/**
 * Who a usage event is recorded for (core#943), captured from a request: plain values a job can
 * carry, so an event recorded later says what the request said. Never who the person is: a
 * pseudonym that changes every day, the audience and the page's clean address.
 *
 * Get one from UsagePublisherInterface::currentActor(), never build it: the core seals the actors
 * it makes (an HMAC of every field with a key of its own, derived from the application key), and
 * the publisher drops any event whose actor has no valid seal, then checks every value again (the
 * pseudonym's format, a known audience, an address of the actor's kind, a valid IP address and a
 * short User-Agent without control characters). The named constructors
 * below give unsealed actors, which record nothing.
 */
final readonly class UsageActorDTO
{
    /** The audience of the system's own events */
    public const string SYSTEM_AUDIENCE = 'system';

    /** Longest User-Agent kept; a longer one is cut when the request's actor is made */
    public const int MAX_USER_AGENT_LENGTH = 500;

    /** C0, DEL and C1 control characters (with the `u` flag) */
    public const string CONTROL_CHARACTERS = '/[\x00-\x1f\x7f\x{80}-\x{9f}]/u';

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
        /**
         * The person's address (`Request::ip()`), only for an actor of a web request: Umami uses it to
         * tell their session and country apart and keeps no copy. Null for the system and untracked.
         */
        #[\SensitiveParameter]
        public ?string $ip = null,
        /** The person's User-Agent, cut to MAX_USER_AGENT_LENGTH; null with the address */
        #[\SensitiveParameter]
        public ?string $userAgent = null,
        /** The core's seal (UsageActorSeal); null: not made by the core, nothing recorded for it */
        public ?string $seal = null,
    ) {}

    /**
     * An actor queued before the address and User-Agent existed has neither: it has no valid seal
     * now either, so it records nothing, but it must still be readable.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(
        #[\SensitiveParameter]
        array $data,
    ): void {
        $this->measured = $data['measured'];
        $this->pseudonym = $data['pseudonym'];
        $this->audience = $data['audience'];
        $this->origin = $data['origin'];
        $this->panel = $data['panel'];
        $this->url = $data['url'];
        $this->ip = $data['ip'] ?? null;
        $this->userAgent = $data['userAgent'] ?? null;
        $this->seal = $data['seal'] ?? null;
    }

    /**
     * @internal the core's UsageActorSeal alone
     */
    public function withSeal(string $seal): self
    {
        return new self($this->measured, $this->pseudonym, $this->audience, $this->origin, $this->panel, $this->url, $this->ip, $this->userAgent, $seal);
    }

    /**
     * @internal the core's RequestUsageActor alone
     */
    public static function measured(
        ?string $pseudonym,
        string $audience,
        UsageOrigin $origin,
        bool $panel,
        ?string $url,
        #[\SensitiveParameter] ?string $ip = null,
        #[\SensitiveParameter] ?string $userAgent = null,
    ): self {
        return new self(true, $pseudonym, $audience, $origin, $panel, $url, $ip, $userAgent);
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
            ? new self(true, $this->pseudonym, $this->audience, UsageOrigin::Staff, true, $url, $this->ip, $this->userAgent)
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
