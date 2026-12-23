<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/**
 * Modules an erasure does not cover (core#1057, core#1083), each kind put right in its own way: turned
 * on, updated or installed again.
 */
final readonly class ModulesLeftOutDTO
{
    /**
     * @param  list<string>  $inactive  installed but not running, by module name: they keep their data
     * @param  list<string>  $undeclared  running, but they do not say what they keep: they may keep some
     * @param  list<string>  $uninstalled  uninstalled leaving their data (core#1070), by the name people read
     */
    public function __construct(
        public array $inactive = [],
        public array $undeclared = [],
        public array $uninstalled = [],
    ) {}

    /**
     * From what an answer about personal data names, whose inactive modules include the uninstalled ones.
     *
     * @param  list<string>  $inactive
     * @param  list<string>  $undeclared
     * @param  list<string>  $uninstalled
     */
    public static function tellingApart(array $inactive, array $undeclared, array $uninstalled): self
    {
        return new self(array_values(array_diff($inactive, $uninstalled)), $undeclared, $uninstalled);
    }

    public function isEmpty(): bool
    {
        return $this->inactive === [] && $this->undeclared === [] && $this->uninstalled === [];
    }

    public function with(self $other): self
    {
        return new self(
            array_values(array_unique([...$this->inactive, ...$other->inactive])),
            array_values(array_unique([...$this->undeclared, ...$other->undeclared])),
            array_values(array_unique([...$this->uninstalled, ...$other->uninstalled])),
        );
    }
}
