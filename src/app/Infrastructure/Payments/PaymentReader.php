<?php

declare(strict_types=1);

namespace App\Infrastructure\Payments;

use App\Application\Payments\Contracts\PaymentSourceInterface;
use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use App\Application\Payments\DTOs\PaymentDescriptionsResultDTO;
use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\DTOs\PaymentHistoryPageDTO;
use App\Application\Payments\DTOs\PaymentHistoryResultDTO;
use App\Application\Payments\DTOs\PaymentResultDTO;
use App\Application\Payments\DTOs\PaymentSourceRegistrationDTO;
use App\Application\Payments\DTOs\PaymentSourceSummaryDTO;
use App\Application\Payments\PaymentDay;
use App\Application\Payments\PaymentText;
use App\Application\Payments\Services\PaymentReaderInterface;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\SiteBlocks\LinkTargetRule;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Reads payment sources for their consumers (core#1024), failing closed per source: each call builds the
 * source from the container (so it never carries one request's state into another), catches anything it
 * throws and checks what it returns. What cannot be read is `Failed`, warned once a day per type and
 * reason, never an answer without a payment. In a history page a payment that breaks the contract is
 * left out alone and told, so one broken record never stops a whole load. Bound scoped, so a
 * long-running worker warns again the next day.
 */
final readonly class PaymentReader implements PaymentReaderInterface
{
    private DailyWarnings $warnings;

    /**
     * @param  Cache|null  $cache  where warnings are remembered; the default store, asked for only when warning
     */
    public function __construct(
        private PaymentSourceRegistryInterface $registry,
        private Application $container,
        ?Cache $cache = null,
    ) {
        $this->warnings = new DailyWarnings(
            PaymentSourceRegistry::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
    }

    public function sources(): array
    {
        $summaries = [];

        foreach ($this->registry->all() as $registration) {
            $source = $this->build($registration);
            if (! $source instanceof PaymentSourceInterface) {
                continue;
            }

            try {
                $label = trim($source->label());
            } catch (Throwable $exception) {
                $this->warn($registration, 'label', $exception);

                continue;
            }

            if ($label === '') {
                $this->warn($registration, 'label');

                continue;
            }

            $summaries[] = new PaymentSourceSummaryDTO($registration->type, $label, $registration->module);
        }

        return $summaries;
    }

    public function payment(string $type, string $paymentId): PaymentResultDTO
    {
        $registration = $this->registry->find($type);
        if (! $registration instanceof PaymentSourceRegistrationDTO) {
            return $this->registry->isUnavailable($type) ? PaymentResultDTO::failed() : PaymentResultDTO::missing();
        }

        $paymentId = ActivityIdentifierRule::stableId($paymentId);

        // Nothing the publisher lets through carries such an id: no payment has it
        if ($paymentId === null) {
            return PaymentResultDTO::read(null);
        }

        $source = $this->build($registration);
        if (! $source instanceof PaymentSourceInterface) {
            return PaymentResultDTO::failed();
        }

        try {
            $payment = $source->payment($paymentId);
        } catch (Throwable $exception) {
            $this->warn($registration, 'payment', $exception);

            return PaymentResultDTO::failed();
        }

        if (! $payment instanceof PaymentDTO) {
            return PaymentResultDTO::read(null);
        }

        // Somebody else's payment would be kept under this one's id
        $reason = $payment->invalidReason() ?? ($payment->id === $paymentId ? null : 'other_id');

        if ($reason !== null) {
            $this->warn($registration, 'invalid_payment_'.$reason);

            return PaymentResultDTO::failed();
        }

        $this->warnContactInConcept($registration, $payment);

        return PaymentResultDTO::read($payment);
    }

    public function history(string $type, string $since, ?string $cursor, int $limit): PaymentHistoryResultDTO
    {
        $registration = $this->registry->find($type);
        if (! $registration instanceof PaymentSourceRegistrationDTO) {
            return $this->registry->isUnavailable($type) ? PaymentHistoryResultDTO::failed() : PaymentHistoryResultDTO::missing();
        }

        if (! PaymentDay::isValid($since)) {
            $this->warn($registration, 'invalid_since');

            return PaymentHistoryResultDTO::failed();
        }

        $source = $this->build($registration);
        if (! $source instanceof PaymentSourceInterface) {
            return PaymentHistoryResultDTO::failed();
        }

        $limit = max(1, min($limit, PaymentHistoryPageDTO::MAX_LIMIT));

        try {
            $page = $source->history($since, $cursor, $limit);
        } catch (Throwable $exception) {
            $this->warn($registration, 'history', $exception);

            return PaymentHistoryResultDTO::failed();
        }

        // A page that points back to itself would make a walk go round forever
        if (count($page->payments) > $limit || ($cursor !== null && $page->nextCursor === $cursor)) {
            $this->warn($registration, 'invalid_page');

            return PaymentHistoryResultDTO::failed();
        }

        return $this->withoutInvalidPayments($registration, $page, $since);
    }

    public function describe(string $type, array $paymentIds, ?Authenticatable $viewer): PaymentDescriptionsResultDTO
    {
        $registration = $this->registry->find($type);
        if (! $registration instanceof PaymentSourceRegistrationDTO) {
            return $this->registry->isUnavailable($type) ? PaymentDescriptionsResultDTO::failed() : PaymentDescriptionsResultDTO::missing();
        }

        $asked = array_values(array_unique(array_filter(
            array_map(ActivityIdentifierRule::stableId(...), $paymentIds),
            static fn (?string $id): bool => $id !== null,
        )));

        if ($asked === []) {
            return PaymentDescriptionsResultDTO::read([]);
        }

        $source = $this->build($registration);
        if (! $source instanceof PaymentSourceInterface) {
            return PaymentDescriptionsResultDTO::failed();
        }

        try {
            $described = $source->describe($asked, $viewer);
        } catch (Throwable $exception) {
            $this->warn($registration, 'describe', $exception);

            return PaymentDescriptionsResultDTO::failed();
        }

        $wanted = array_fill_keys($asked, true);
        $descriptions = [];
        $malformed = 0;

        foreach ($described as $key => $description) {
            $key = ActivityIdentifierRule::stableId((string) $key);

            // Another payer's name would be shown on this payment
            if (! $this->isValidDescription($description) || $description->paymentId !== $key) {
                $malformed++;

                continue;
            }

            // Only what was asked, each once
            if (! isset($wanted[$key])) {
                continue;
            }

            unset($wanted[$key]);
            $link = $description->url === null ? null : $this->link($description->url);
            $descriptions[] = $link === $description->url ? $description : new PaymentDescriptionDTO($description->paymentId, $description->title, $link);
        }

        if ($malformed > 0) {
            $this->warn($registration, 'invalid_description');

            // Nothing well formed at all (a list instead of a map keyed by id): the source is broken
            if ($malformed === count($described)) {
                return PaymentDescriptionsResultDTO::failed();
            }
        }

        return PaymentDescriptionsResultDTO::read($descriptions);
    }

    /**
     * The page without the payments that break the contract, each warned by its reason and told apart in
     * the result: they exist, so nobody may take them for payments the source no longer holds.
     */
    private function withoutInvalidPayments(PaymentSourceRegistrationDTO $registration, PaymentHistoryPageDTO $page, string $since): PaymentHistoryResultDTO
    {
        $times = array_count_values(array_map(static fn (PaymentDTO $payment): string => $payment->id, $page->payments));
        $payments = [];
        $rejectedIds = [];
        $rejectedCount = 0;

        foreach ($page->payments as $payment) {
            $reason = $payment->invalidReason() ?? match (true) {
                $payment->paidOn < $since => 'before_since',
                // Which of the two is true cannot be known
                $times[$payment->id] > 1 => 'repeated',
                default => null,
            };

            if ($reason === null) {
                $this->warnContactInConcept($registration, $payment);
                $payments[] = $payment;

                continue;
            }

            $this->warn($registration, 'invalid_payment_'.$reason);
            $rejectedCount++;

            if ($reason !== 'id') {
                $rejectedIds[$payment->id] = $payment->id;
            }
        }

        return PaymentHistoryResultDTO::read($payments, $page->nextCursor, array_values($rejectedIds), $rejectedCount);
    }

    /**
     * An email in a concept breaks the contract, but the money was received: the payment is not refused,
     * and the warning never carries the text.
     */
    private function warnContactInConcept(PaymentSourceRegistrationDTO $registration, PaymentDTO $payment): void
    {
        if (PaymentText::holdsEmail($payment->concept)) {
            $this->warn($registration, 'contact_in_concept');
        }
    }

    /**
     * Built for this call; null (with a warning) when it cannot be built or is no longer what was registered.
     */
    private function build(PaymentSourceRegistrationDTO $registration): ?PaymentSourceInterface
    {
        try {
            $source = $this->container->make($registration->class);

            if ($source instanceof PaymentSourceInterface && $source->type() === $registration->type) {
                return $source;
            }
        } catch (Throwable $exception) {
            $this->warn($registration, 'build', $exception);

            return null;
        }

        $this->warn($registration, 'type_changed');

        return null;
    }

    /** Read as mixed: a module may return anything, whatever its PHPDoc says */
    private function isValidDescription(mixed $description): bool
    {
        return $description instanceof PaymentDescriptionDTO && $description->invalidReason() === null;
    }

    /** The link as LinkTargetRule normalises it, or null when it is refused; http only where the site itself runs on it */
    private function link(string $url): ?string
    {
        return LinkTargetRule::normalize($url, $this->container->environment('local', 'testing'));
    }

    /**
     * Context names the source and the reason, never a payment, and an exception only by its class: a
     * module's message may carry what a person can see.
     */
    private function warn(PaymentSourceRegistrationDTO $registration, string $reason, ?Throwable $exception = null): void
    {
        $context = [
            'type' => $registration->type,
            'module' => $registration->module,
            'class' => $registration->class,
            'reason' => $reason,
        ];

        if ($exception instanceof Throwable) {
            $context['exception'] = $exception::class;
        }

        $this->warnings->warn('reader|'.$registration->type.'|'.$reason, 'A payment source could not be read or broke its contract; what consumers keep from it stays as it was.', $context);
    }
}
