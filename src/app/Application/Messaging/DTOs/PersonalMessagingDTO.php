<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * The «Mensajes» tab of the account settings (core#903): the person's «Quién puede escribirme», the
 * site's setting, and the people they blocked.
 */
final readonly class PersonalMessagingDTO
{
    /**
     * @param  list<BlockedPersonDTO>  $blocked  latest first
     */
    public function __construct(
        /** WhoCanWrite value */
        public string $whoCanWrite,
        /** MessagingOpenTo value of the site */
        public string $siteOpenTo,
        public array $blocked,
    ) {}

    /**
     * @return array{whoCanWrite: string, siteOpenTo: string, blocked: list<array{name: string, avatarUrl: string|null, key: string}>}
     */
    public function toArray(): array
    {
        return [
            'whoCanWrite' => $this->whoCanWrite,
            'siteOpenTo' => $this->siteOpenTo,
            'blocked' => array_map(static fn (BlockedPersonDTO $person): array => $person->toArray(), $this->blocked),
        ];
    }
}
