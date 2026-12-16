<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics;

use App\Application\Analytics\DTOs\AnalyticsVisitorDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsPseudonymInterface;
use App\Application\Analytics\Services\AnalyticsVisitorInterface;
use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Analytics\Enums\AnalyticsAudience;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The visitor of a request (core#942). The seed lives in the session, not in the session id:
 * Laravel renews the id on signing in but keeps the data, so the day's journey goes on after
 * signing in, and signing out empties the session and with it the seed.
 */
final readonly class SessionAnalyticsVisitor implements AnalyticsVisitorInterface
{
    public const string SEED_KEY = 'analytics_seed';

    private const string SEED = '/^[0-9a-f]{64}$/D';

    public function __construct(
        private AnalyticsConfigurationInterface $configuration,
        private AnalyticsPseudonymInterface $pseudonym,
        private ImpersonationContextInterface $impersonation,
        private AuthorizationServiceInterface $authorization,
        private AssociationMembershipServiceInterface $membership,
        private TimezoneServiceInterface $timezone,
        private LoggerInterface $logger,
    ) {}

    public function current(Request $request): ?AnalyticsVisitorDTO
    {
        try {
            if (self::asksNotToBeTracked($request)
                || ! $this->configuration->enabled()
                || $this->impersonation->isActive()) {
                return null;
            }

            return new AnalyticsVisitorDTO(
                pseudonym: $this->pseudonymOf($request),
                audience: $this->audienceOf($request),
            );
        } catch (Throwable $e) {
            $this->logger->warning('Analytics visitor unreadable; nothing measured', ['exception' => $e::class]);

            return null;
        }
    }

    /**
     * «Do not track» or Global Privacy Control.
     */
    public static function asksNotToBeTracked(Request $request): bool
    {
        return trim((string) $request->header('DNT')) === '1' || trim((string) $request->header('Sec-GPC')) === '1';
    }

    private function pseudonymOf(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $session = $request->session();
        $seed = $session->get(self::SEED_KEY);
        if (! is_string($seed) || preg_match(self::SEED, $seed) !== 1) {
            $seed = $this->pseudonym->newSeed();
            $session->put(self::SEED_KEY, $seed);
        }

        return $this->pseudonym->of($seed, $this->timezone->today());
    }

    private function audienceOf(Request $request): AnalyticsAudience
    {
        $user = $request->user();
        if ($user === null) {
            return AnalyticsAudience::Guest;
        }

        try {
            if ($this->authorization->can($user, 'admin.access')) {
                return AnalyticsAudience::Staff;
            }

            return $this->membership->isAssociationMember($user) ? AnalyticsAudience::Socio : AnalyticsAudience::Member;
        } catch (Throwable $e) {
            $this->logger->warning('Analytics audience unreadable; counted as member', ['exception' => $e::class]);

            return AnalyticsAudience::Member;
        }
    }
}
