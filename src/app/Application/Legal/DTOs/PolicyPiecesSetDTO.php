<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * What the modules say in the privacy policy now, and what cannot be trusted (core#1278). A module whose
 * pieces cannot be used says nothing at all: a module missing a part is a treatment kept quiet, so whoever
 * composes the policy must not take it for complete (`isComplete()`).
 */
final readonly class PolicyPiecesSetDTO
{
    /**
     * @param  list<PolicyPiecesDTO>  $modules  sorted by module name: the core orders the modules, each module orders its own
     * @param  list<string>  $unreadable  modules whose pieces are invalid or cannot be built, sorted
     * @param  array<string, array{class: string, reason: string, detail?: string}>  $problems  why, by module: the class that failed (`-` when it is the module), a closed reason and, for an invalid piece, the field and the rule (never the text)
     * @param  list<string>  $undeclared  running modules that may keep data about people and offer no piece, sorted
     * @param  list<string>  $broken  enabled and compatible modules that did not load (their pieces are not known), sorted
     * @param  list<string>  $inactive  modules installed but not running (disabled, incompatible) or uninstalled leaving data, whose pieces are not loaded: the core says what it knows of them, sorted
     * @param  bool  $modulesRead  false when the installed modules could not be read: nothing can be said to be complete
     */
    public function __construct(
        public array $modules,
        public array $unreadable,
        public array $problems = [],
        public array $undeclared = [],
        public array $broken = [],
        public array $inactive = [],
        public bool $modulesRead = true,
    ) {}

    public function isComplete(): bool
    {
        return $this->unreadable === [] && $this->broken === [] && $this->modulesRead;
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
