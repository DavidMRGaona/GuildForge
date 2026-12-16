<?php

declare(strict_types=1);

namespace App\Domain\Analytics\ValueObjects;

use App\Domain\Analytics\UsageEventRule;

/**
 * The name of a usage event (core#943): `<owner>.<thing>.<verb>`, such as `forum.thread.created`.
 * The owner is `core`, `panel` (the panel's automatic events) or a module name (kebab-case); the
 * thing and the verb are snake_case or kebab-case. Dashboards are built on names, so renaming one
 * is a change of API.
 */
final readonly class UsageEventName
{
    private function __construct(
        public string $value,
        public string $owner,
        public string $thing,
        public string $verb,
    ) {}

    public static function tryFrom(string $name): ?self
    {
        $word = UsageEventRule::wordPattern();
        $pattern = '/^(?<owner>[a-z0-9]+(?:-[a-z0-9]+)*)\.(?<thing>'.$word.')\.(?<verb>'.$word.')$/D';

        if (strlen($name) > UsageEventRule::MAX_NAME_LENGTH || preg_match($pattern, $name, $match) !== 1) {
            return null;
        }

        return new self($name, $match['owner'], $match['thing'], $match['verb']);
    }

    public function isCore(): bool
    {
        return $this->owner === UsageEventRule::CORE_OWNER;
    }

    public function isPanel(): bool
    {
        return $this->owner === UsageEventRule::PANEL_OWNER;
    }
}
