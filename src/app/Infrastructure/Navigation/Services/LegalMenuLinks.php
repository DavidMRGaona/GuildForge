<?php

declare(strict_types=1);

namespace App\Infrastructure\Navigation\Services;

use App\Application\Services\LegalPageServiceInterface;
use App\Domain\Navigation\Enums\LegalLinkObstacle;
use App\Infrastructure\Legal\PublishedLegalPages;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Menu links to a legal page nobody has published lead to a 404 (core#1369). Which pages are published is
 * said by the legal pages themselves, asked once per request and only when a menu has such a link: bound
 * scoped. When they cannot say, these links alone are left out, and it is told once an hour.
 */
final class LegalMenuLinks
{
    private const string ROUTE = 'legal.show';

    /** @var array<string, string>|null Titles by slug; null when they could not be read */
    private ?array $published = null;

    private bool $asked = false;

    public function __construct(
        private readonly LegalPageServiceInterface $legalPages,
        private readonly PublishedLegalPages $publishedPages,
    ) {}

    /**
     * What keeps the link from being drawn, or null when nothing does or it leads anywhere else. The
     * address goes before the page, as in MenuItemHrefResolver.
     *
     * @param  array<string, mixed>  $routeParams
     */
    public function obstacleFor(?string $url, ?string $route, array $routeParams): ?LegalLinkObstacle
    {
        $slug = $url !== null && $url !== ''
            ? $this->ownPath($url)
            : ($route === self::ROUTE ? $routeParams['slug'] ?? null : null);

        if (! is_string($slug) || ! $this->legalPages->isValidSlug($slug)) {
            return null;
        }

        $published = $this->publishedPages();

        return match (true) {
            $published === null => LegalLinkObstacle::Unknown,
            isset($published[$slug]) => null,
            default => LegalLinkObstacle::Unpublished,
        };
    }

    /**
     * The path of an address of this site, without slashes at the ends; null for any other
     */
    private function ownPath(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['path']) || ! in_array(strtolower($parts['scheme'] ?? 'https'), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['host']) && ! in_array($this->withoutWww($parts['host']), $this->ownHosts(), true)) {
            return null;
        }

        return trim(rawurldecode($parts['path']), '/');
    }

    /**
     * @return list<string>
     */
    private function ownHosts(): array
    {
        return array_map(
            fn (string $url): string => $this->withoutWww((string) parse_url($url, PHP_URL_HOST)),
            [(string) config('app.url'), url('/')],
        );
    }

    private function withoutWww(string $host): string
    {
        return (string) preg_replace('/\Awww\./', '', strtolower($host));
    }

    /**
     * @return array<string, string>|null
     */
    private function publishedPages(): ?array
    {
        if ($this->asked) {
            return $this->published;
        }

        $this->asked = true;

        try {
            $this->published = $this->publishedPages->titles();
        } catch (Throwable $exception) {
            $this->report($exception);
        }

        return $this->published;
    }

    private function report(Throwable $exception): void
    {
        try {
            $isFirst = Cache::add('menu:legal-check-failed', true, now()->addHour());
        } catch (Throwable) {
            $isFirst = true;
        }

        if ($isFirst) {
            Log::warning('Menu links to legal pages left out: whether they are published could not be checked', [
                'exception' => $exception::class,
            ]);
        }
    }
}
