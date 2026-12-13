<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * What the moderation sees of a report (core#906): the frozen copy, with names resolved now, and the
 * account that really wrote the reported message, even when a party signs it.
 */
final readonly class ReportedCopyDTO
{
    /**
     * @param  list<array{number: int, kind: string, signer: string|null, subject: string|null, text: string|null, reported: bool}>  $entries
     */
    public function __construct(
        public array $entries,
        public string $reason,
        public ?string $note,
        public ?string $authorId,
        public ?string $authorName,
        public ?string $signedAs,
    ) {}
}
