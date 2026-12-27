<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Proposals\Services\ProposalSettingsServiceInterface;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use Throwable;

/**
 * The policy is resolved on each call (it is scoped, and a period may change at any moment) and
 * only when the text holds a label, so a page without them never depends on «Privacidad».
 */
final readonly class RetentionLabels implements RetentionLabelsInterface
{
    public function __construct(
        private UsageStatisticsLabels $statistics = new UsageStatisticsLabels,
    ) {}

    public function resolve(string $html): string
    {
        // The data of the analytics tool (core#1306) are read when shown too, and sentences of their own
        $html = $this->statistics->resolve($html);

        if (! str_contains(strtolower($html), 'plazo_')) {
            return $html;
        }

        $texts = [];

        // One pass: a value never holds a label that gets filled in again, and a period is worked out once per label
        return preg_replace_callback(RetentionLabel::PATTERN, function (array $match) use (&$texts): string {
            $label = RetentionLabel::fromName($match[1]);

            // Not one of ours (a typo): left as it was written, so whoever reads the page sees it
            if (! $label instanceof RetentionLabel) {
                return $match[0];
            }

            return $texts[$label->value] ??= e($this->text($label));
        }, $html) ?? $html;
    }

    private function text(RetentionLabel $label): string
    {
        try {
            $policy = resolve(RetentionPolicyInterface::class);

            return match ($label) {
                RetentionLabel::FormerMembers => $this->formerMembers($policy),
                RetentionLabel::DeletionGrace => $this->amount($policy->deletionGrace()),
                RetentionLabel::EmailLog => $this->amount($this->required($policy, RetentionPeriodKey::EmailLog)),
                RetentionLabel::CookieConsentLog => $this->amount($this->required($policy, RetentionPeriodKey::CookieConsentLog)),
                RetentionLabel::ArchivedContacts => $this->amount($this->required($policy, RetentionPeriodKey::ArchivedContacts)),
                RetentionLabel::DataRequests => $this->amount($this->required($policy, RetentionPeriodKey::DataRequests)),
                RetentionLabel::InternalLogs => $this->clause($policy, RetentionPeriodKey::InternalLogs),
                RetentionLabel::AccountingRecords => $this->clause($policy, RetentionPeriodKey::AccountingRecords),
                RetentionLabel::RejectedProposals => $this->days(resolve(ProposalSettingsServiceInterface::class)->settings()->rejectedRetentionDays),
                RetentionLabel::AccountInactivity => $this->inactivity($policy),
                RetentionLabel::GuestAnonymization => $this->guests($policy),
            };
        } catch (RetentionPolicyUnavailableException) {
            return $this->unavailable($label);
        } catch (Throwable) {
            // Whatever fails, the page keeps working and says nothing it cannot back
            return $this->unavailable($label);
        }
    }

    /**
     * These periods cannot be switched off: a missing one is a policy that cannot be trusted.
     */
    private function required(RetentionPolicyInterface $policy, RetentionPeriodKey $key): RetentionPeriod
    {
        return $policy->period($key) ?? throw RetentionPolicyUnavailableException::malformed();
    }

    /**
     * Read with period(), not formerMembers(): that one cannot say the period is switched off
     */
    private function formerMembers(RetentionPolicyInterface $policy): string
    {
        $period = $policy->period(RetentionPeriodKey::FormerMembers);

        if (! $period instanceof RetentionPeriod) {
            return (string) __('legal.retention.former_members_off');
        }

        return (string) __('legal.retention.former_members_on', ['period' => $this->amount($period)]);
    }

    /**
     * Read with period(): these can be switched off, and then what they keep has no end date
     */
    private function clause(RetentionPolicyInterface $policy, RetentionPeriodKey $key): string
    {
        $period = $policy->period($key);

        return $period instanceof RetentionPeriod
            ? (string) __('legal.retention.'.$key->value.'_on', ['period' => $this->amount($period)])
            : (string) __('legal.retention.'.$key->value.'_off');
    }

    private function inactivity(RetentionPolicyInterface $policy): string
    {
        $period = $policy->accountInactivity();

        if (! $period instanceof RetentionPeriod) {
            return (string) __('legal.retention.inactivity_off');
        }

        return (string) __('legal.retention.inactivity_on', [
            'period' => $this->amount($period),
            'notice' => $this->amount($policy->inactivityNotice()),
            'grace' => $this->amount($policy->deletionGrace()),
        ]);
    }

    private function guests(RetentionPolicyInterface $policy): string
    {
        $period = $policy->guestAnonymization();

        if (! $period instanceof RetentionPeriod) {
            return (string) __('legal.retention.guests_off');
        }

        return (string) __('legal.retention.guests_on', ['period' => $this->amount($period)]);
    }

    /**
     * «1 año», «2 años», «1 día», «14 días»
     */
    private function amount(RetentionPeriod $period): string
    {
        return trans_choice('legal.retention.'.$period->unit->value, $period->amount, ['count' => $period->amount]);
    }

    private function days(int $days): string
    {
        return trans_choice('legal.retention.days', $days, ['count' => $days]);
    }

    private function unavailable(RetentionLabel $label): string
    {
        LabelFailures::note();

        return (string) __('legal.retention.unavailable.'.$label->value);
    }
}
