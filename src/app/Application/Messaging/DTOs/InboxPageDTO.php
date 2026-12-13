<?php

declare(strict_types=1);

namespace App\Application\Messaging\DTOs;

/**
 * A page of a person's inbox, latest activity first.
 */
final readonly class InboxPageDTO
{
    /**
     * @param  list<ConversationSummaryDTO>  $rows
     */
    public function __construct(
        public array $rows,
        public int $total,
        public int $page,
        public int $perPage,
    ) {}
}
