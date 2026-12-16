<?php

declare(strict_types=1);

namespace App\Application\Analytics\DTOs;

use App\Domain\Analytics\ValueObjects\UsageFilterRule;
use Closure;
use InvalidArgumentException;

/**
 * A filter of a page, declared by whoever owns the page (core#944): a key, the Inertia component
 * it lives on and the values it may report. The values are one of:
 *
 * - a closed list (`['rpg', 'wargames']`): only these are ever sent as such;
 * - a closure that returns the list when the page is built (tags that exist, game systems), so
 *   the list lives in the data and is read only for that page;
 * - `null`: an open filter (free text, dates). Its value is never sent, only that it was used.
 *
 * Anything outside the list is sent as `set`, never as itself.
 */
final readonly class UsageFilterDTO
{
    /**
     * @param  array<mixed>|Closure(): array<mixed>|null  $values
     */
    public function __construct(
        public string $key,
        public string $page,
        public array|Closure|null $values = null,
    ) {
        if (! UsageFilterRule::isKey($key)) {
            throw new InvalidArgumentException(sprintf('The usage filter key "%s" must be lower snake case, up to 40 characters.', $key));
        }

        if (! UsageFilterRule::isPage($page)) {
            throw new InvalidArgumentException(sprintf('The usage filter page "%s" is not an Inertia component name.', $page));
        }

        if (is_array($values)) {
            foreach ($values as $value) {
                if (! is_string($value) || ! UsageFilterRule::isValue($value)) {
                    throw new InvalidArgumentException(sprintf('The usage filter "%s" lists a value that is not a short lower case word (or is "set"/"none").', $key));
                }
            }

            if (count($values) > UsageFilterRule::MAX_VALUES) {
                throw new InvalidArgumentException(sprintf('The usage filter "%s" lists more than %d values.', $key, UsageFilterRule::MAX_VALUES));
            }
        }
    }

    /**
     * @param  list<string>  $values
     */
    public static function closed(string $key, string $page, array $values): self
    {
        return new self($key, $page, $values);
    }

    /**
     * @param  Closure(): array<mixed>  $values
     */
    public static function fromData(string $key, string $page, Closure $values): self
    {
        return new self($key, $page, $values);
    }

    public static function open(string $key, string $page): self
    {
        return new self($key, $page);
    }
}
