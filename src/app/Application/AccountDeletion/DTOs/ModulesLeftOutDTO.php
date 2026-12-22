<?php

declare(strict_types=1);

namespace App\Application\AccountDeletion\DTOs;

/** Installed modules an erasure does not cover (core#1057, core#1083), by module name */
final readonly class ModulesLeftOutDTO
{
    /**
     * @param  list<string>  $inactive  not running: they keep their data
     * @param  list<string>  $undeclared  running, but they do not say what they keep: they may keep some
     */
    public function __construct(
        public array $inactive = [],
        public array $undeclared = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->inactive === [] && $this->undeclared === [];
    }

    public function with(self $other): self
    {
        return new self(
            array_values(array_unique([...$this->inactive, ...$other->inactive])),
            array_values(array_unique([...$this->undeclared, ...$other->undeclared])),
        );
    }
}
