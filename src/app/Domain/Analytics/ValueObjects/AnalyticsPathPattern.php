<?php

declare(strict_types=1);

namespace App\Domain\Analytics\ValueObjects;

/**
 * A path of the site as usage analytics lists them (core#942): an exact path (`/eventos`) or
 * everything below one (`/eventos/*`, not `/eventos` itself). Only plain paths: no query, fragment,
 * host, `..` or wildcard elsewhere, so a list can never name more than it says.
 */
final readonly class AnalyticsPathPattern
{
    public const int MAX_LENGTH = 200;

    /** At most this many patterns are kept from a list */
    public const int MAX_ITEMS = 30;

    private const string SEGMENT = '[A-Za-z0-9._~-]+';

    private function __construct(
        private string $path,
        private bool $prefix,
    ) {}

    public static function tryFrom(string $value): ?self
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > self::MAX_LENGTH) {
            return null;
        }

        $prefix = str_ends_with($value, '/*');
        $path = $prefix ? substr($value, 0, -2) : $value;
        $path = $path === '/' ? '/' : rtrim($path, '/');

        if ($path === '' && $prefix) {
            $path = '/';
        }

        if (preg_match('#^/(?:'.self::SEGMENT.'(?:/'.self::SEGMENT.')*)?$#D', $path) !== 1) {
            return null;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return null;
            }
        }

        return new self($path, $prefix);
    }

    /**
     * The valid patterns of a list separated by commas or lines, without repeats, at most MAX_ITEMS.
     *
     * @param  string|list<string>  $value
     * @return list<self>
     */
    public static function listFrom(string|array $value): array
    {
        $items = is_array($value) ? $value : (preg_split('/[,\r\n]+/', $value) ?: []);
        $patterns = [];

        foreach ($items as $item) {
            $pattern = self::tryFrom($item);
            if ($pattern instanceof self) {
                $patterns[$pattern->toString()] = $pattern;
            }
        }

        return array_slice(array_values($patterns), 0, self::MAX_ITEMS);
    }

    /**
     * @param  list<self>  $patterns
     */
    public static function anyMatches(array $patterns, string $path): bool
    {
        return array_any($patterns, fn ($pattern) => $pattern->matches($path));
    }

    /**
     * A path of the site, without query or fragment; a trailing slash does not count.
     */
    public function matches(string $path): bool
    {
        $path = $path === '/' ? '/' : rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        if (! $this->prefix) {
            return $path === $this->path;
        }

        $base = $this->path === '/' ? '' : $this->path;

        return str_starts_with($path, $base.'/') && strlen($path) > strlen($base) + 1;
    }

    public function isPrefix(): bool
    {
        return $this->prefix;
    }

    /**
     * The path itself, or the one everything below is matched for a prefix (`/` for `/*`).
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Whether some path matches both patterns.
     */
    public function overlaps(self $other): bool
    {
        if (! $this->prefix && ! $other->prefix) {
            return $this->path === $other->path;
        }

        if (! $this->prefix) {
            return $other->matches($this->path);
        }

        if (! $other->prefix) {
            return $this->matches($other->path);
        }

        return $this->isWithin($this->path, $other->path) || $this->isWithin($other->path, $this->path);
    }

    /**
     * Whether `$path` is `$base` or below it.
     */
    private function isWithin(string $path, string $base): bool
    {
        return $base === '/' || $path === $base || str_starts_with($path, $base.'/');
    }

    /**
     * A segment that is an id or a token rather than words: digits alone, a UUID, a long
     * hexadecimal string, or a long opaque one mixing digits, capitals and small letters (slugs are
     * written in small letters). The browser's tracker writes the same ones as `*`
     * (resources/js/utils/analytics/paths.ts), except digits alone, which a visit's address keeps.
     */
    public static function looksLikeIdentifier(string $segment): bool
    {
        $bare = (string) preg_replace('/\.[a-z0-9]{1,5}$/i', '', $segment);

        return preg_match('/^\d+$/D', $bare) === 1
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $bare) === 1
            || preg_match('/^[0-9a-f]{24,}$/iD', $bare) === 1
            || (preg_match('/^[A-Za-z0-9_-]{24,}$/D', $bare) === 1
                && preg_match('/\d/', $bare) === 1 && preg_match('/[A-Z]/', $bare) === 1 && preg_match('/[a-z]/', $bare) === 1);
    }

    public function toString(): string
    {
        if (! $this->prefix) {
            return $this->path;
        }

        return ($this->path === '/' ? '' : $this->path).'/*';
    }
}
