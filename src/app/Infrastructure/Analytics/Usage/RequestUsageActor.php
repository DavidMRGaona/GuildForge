<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\AnalyticsVisitorDTO;
use App\Application\Analytics\DTOs\UsageActorDTO;
use App\Application\Analytics\Services\AnalyticsVisitorInterface;
use App\Domain\Analytics\Enums\UsageOrigin;
use Filament\Facades\Filament;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Livewire\Livewire;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Who the current request is, for usage events (core#943), and the only place actors are made:
 * the visitor the browser's tracker is measured as (pseudonym and audience, core#942), whether it
 * came from the panel and the page's clean address. A request nothing may be measured for (off,
 * «do not track», impersonating) is untracked; a console process without a request (a job, a
 * command) is the system.
 *
 * The page is the one the person was on: the page itself for a visit, the page a Livewire call
 * was made on, and for a form sent to another address (an Inertia POST or PUT) the page of the
 * same site it was sent from (`Referer`), none otherwise (the event then carries its module's fixed address). A request that is
 * never measured (by its path, its route's name or a page's mark) names no page at all.
 */
final readonly class RequestUsageActor
{
    private const array PAGE_METHODS = ['GET', 'HEAD'];

    public function __construct(
        private Container $container,
        private Application $app,
        private AnalyticsVisitorInterface $visitor,
        private UsagePagePath $paths,
        private UsageActorSeal $seal,
        private LoggerInterface $logger,
    ) {}

    public function current(): UsageActorDTO
    {
        try {
            /** @var Request $request */
            $request = $this->container->make('request');
            if (! $request->route() instanceof Route && $this->app->runningInConsole()) {
                return $this->seal->seal(UsageActorDTO::system());
            }

            $visitor = $this->visitor->current($request);
            if (! $visitor instanceof AnalyticsVisitorDTO) {
                return UsageActorDTO::untracked();
            }

            [$path, $own] = $this->pageOf($request);
            $panel = ($path !== null && UsagePagePath::isPanel($path)) || $this->servingPanel();

            return $this->seal->seal(UsageActorDTO::measured(
                pseudonym: $visitor->pseudonym,
                audience: $visitor->audience->value,
                origin: $panel ? UsageOrigin::Staff : UsageOrigin::Person,
                panel: $panel,
                url: match (true) {
                    $panel => $this->paths->panel($path ?? '/'),
                    $path === null => null,
                    default => $this->paths->site($path, $own ? $request : null),
                },
            ));
        } catch (Throwable $e) {
            $this->logger->warning('Usage analytics could not tell who the request is; nothing recorded for it', ['exception' => $e::class]);

            return UsageActorDTO::untracked();
        }
    }

    /**
     * The path of the page the person was on, and whether it is the request's own.
     *
     * @return array{0: ?string, 1: bool}
     */
    private function pageOf(Request $request): array
    {
        if (Livewire::isLivewireRequest()) {
            return [UsagePagePath::normalise((string) Livewire::originalPath()) ?? '/', false];
        }

        $own = UsagePagePath::normalise($request->path()) ?? '/';
        // A request that is never measured never names a page, not even the one it came from: the
        // event goes with its module's fixed address
        if (in_array($request->getMethod(), self::PAGE_METHODS, true) || $this->paths->excludesRequest($request)) {
            return [$own, true];
        }

        // A form sent elsewhere names the page it was sent from. Without a same-site `Referer` it
        // names none: its own address can hold a profile address or the like, never a page's
        $referer = $this->sameSiteReferer($request);

        return $referer === null ? [null, false] : [$referer, false];
    }

    private function sameSiteReferer(Request $request): ?string
    {
        $referer = $request->headers->get('referer');
        if (! is_string($referer) || $referer === '') {
            return null;
        }

        $parts = parse_url($referer);
        $site = parse_url((string) config('app.url'), PHP_URL_HOST);
        $hosts = array_map(strtolower(...), array_filter([$request->getHost(), is_string($site) ? $site : null]));
        if (! is_array($parts) || ! isset($parts['host']) || ! in_array(strtolower($parts['host']), $hosts, true)) {
            return null;
        }

        return UsagePagePath::normalise($parts['path'] ?? '/');
    }

    private function servingPanel(): bool
    {
        try {
            return Filament::isServing();
        } catch (Throwable) {
            return false;
        }
    }
}
