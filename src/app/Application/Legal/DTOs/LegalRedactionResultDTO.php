<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What covering a datum did (core#1286). Never carries the datum.
 */
final readonly class LegalRedactionResultDTO
{
    public function __construct(
        public int $versions,
        /** @var list<string> The pages whose last version still says it (slugs, in the order of the pages) */
        public array $stillIn = [],
    ) {}
}
