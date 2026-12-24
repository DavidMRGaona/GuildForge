<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What the modules say in the privacy policy now, and what cannot be trusted (core#1278). A module that
 * is unreadable (a class broke, a piece is invalid, its key is not its own) says nothing at all: a module
 * missing a part is a treatment kept quiet, so whoever composes the policy must not take it for complete.
 */
final readonly class PolicyPiecesSetDTO
{
    /**
     * @param  list<PolicyPiecesDTO>  $modules  sorted by module name
     * @param  list<string>  $unreadable  modules whose pieces cannot be used, sorted
     * @param  list<string>  $undeclared  running modules that may keep data about people and offer no piece, sorted
     */
    public function __construct(
        public array $modules,
        public array $unreadable,
        public array $undeclared,
    ) {}

    public function isComplete(): bool
    {
        return $this->unreadable === [];
    }

    public function forModule(string $module): ?PolicyPiecesDTO
    {
        foreach ($this->modules as $pieces) {
            if ($pieces->module === $module) {
                return $pieces;
            }
        }

        return null;
    }
}
