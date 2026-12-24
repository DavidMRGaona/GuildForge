<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * Everything one module says in the privacy policy, as read from its classes (core#1278): checked, sorted
 * by order and then by key or text, and merged when the module offers several classes.
 */
final readonly class PolicyPiecesDTO
{
    /**
     * @param  list<PolicyUseDTO>  $uses
     * @param  list<PolicyCategoryDTO>  $categories
     * @param  list<PolicyLineDTO>  $retention
     * @param  list<PolicyLineDTO>  $recipients
     * @param  list<PolicyLineDTO>  $transfers
     * @param  list<PolicyLineDTO>  $leaving
     * @param  list<PolicyListItemDTO>  $listItems
     */
    public function __construct(
        public string $module,
        public array $uses = [],
        public array $categories = [],
        public array $retention = [],
        public array $recipients = [],
        public array $transfers = [],
        public array $leaving = [],
        public array $listItems = [],
    ) {}
}
