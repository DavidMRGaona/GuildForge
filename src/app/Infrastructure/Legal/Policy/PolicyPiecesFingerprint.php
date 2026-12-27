<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;

/**
 * Of what a module says in the policy (core#1286): only the words people read and where they go, so the same text has
 * the same fingerprint whether the module says it, its copy or the core's reserve, and renaming a key changes nothing.
 *
 * @internal
 */
final class PolicyPiecesFingerprint
{
    public static function of(PolicyPiecesDTO $pieces): string
    {
        $lines = static fn (array $lines): array => array_map(static fn (PolicyLineDTO $line): string => $line->text, $lines);

        return hash('sha256', json_encode([
            array_map(static fn (PolicyUseDTO $use): array => [$use->title, $use->data, $use->legalBasis, $use->mandatory, $use->retention], $pieces->uses),
            array_map(static fn (PolicyCategoryDTO $category): array => [$category->label, $category->text], $pieces->categories),
            $lines($pieces->retention),
            $lines($pieces->recipients),
            $lines($pieces->transfers),
            $lines($pieces->leaving),
            array_map(static fn (PolicyListItemDTO $item): array => [$item->slot->value, $item->text], $pieces->listItems),
        ], JSON_THROW_ON_ERROR));
    }
}
