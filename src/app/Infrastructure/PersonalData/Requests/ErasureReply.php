<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Requests;

use App\Application\PersonalData\DTOs\PersonalDataErasedDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Infrastructure\PersonalData\ModuleLabels;
use App\Infrastructure\PersonalData\Sources\DataRequestsPersonalDataSource;
use Carbon\CarbonImmutable;

/**
 * What the association may answer whoever asked for their data to be erased (core#1059): what was done,
 * what is kept and why, and where to complain (arts. 12.3 and 12.4 GDPR). No mail is sent: one would
 * write the address down again. It never names the person.
 */
final readonly class ErasureReply
{
    private const string TEXTS = 'personal_data.requests.reply.';

    public function __construct(
        private SiteBrandingServiceInterface $branding,
        private TimezoneServiceInterface $timezone,
        private ModuleLabels $moduleLabels,
        private RetentionPolicyInterface $retention,
    ) {}

    public function for(PersonalDataErasedDTO $erased): string
    {
        $toReview = array_filter($erased->kept, static fn (PersonalDataSourceErasureDTO $source): bool => $source->erasure->needsReview);
        // What was done before with this person is told below, with what is done now
        $kept = array_filter(
            array_diff_key($erased->kept, $toReview),
            static fn (PersonalDataSourceErasureDTO $source): bool => $source->key !== DataRequestsPersonalDataSource::KEY,
        );
        $modules = [
            ...$this->moduleLabels->of([...$erased->modules->inactive, ...$erased->modules->undeclared]),
            ...$erased->modules->uninstalled,
        ];
        $pending = [
            ...array_map(static fn (PersonalDataSourceErasureDTO $source): string => $source->erasure->restErased ? __(self::TEXTS.'part', ['what' => $source->label]) : $source->label.'.', $toReview),
            ...array_map(static fn (string $module): string => __(self::TEXTS.'module', ['module' => $module]), $modules),
            ...($erased->addressLeftOut ? [__(self::TEXTS.'address_left_out')] : []),
            ...($erased->otherAccounts > 0 ? [trans_choice(self::TEXTS.'other_accounts', $erased->otherAccounts)] : []),
        ];

        return implode("\n\n", array_filter([
            __(self::TEXTS.'opening.'.$erased->progress()->value, [
                'site' => $this->branding->siteName(),
                'day' => $this->timezone->format(now(), 'd/m/Y'),
            ]),
            $kept === [] ? null : implode("\n", [__(self::TEXTS.'kept'), ...array_map($this->line(...), $kept)]),
            $pending === [] ? null : implode("\n", [
                __(self::TEXTS.'review'),
                ...array_map(static fn (string $what): string => __(self::TEXTS.'review_line', ['what' => $what]), $pending),
            ]),
            $this->log($erased),
            __(self::TEXTS.'complain'),
        ]));
    }

    /**
     * That it is written down, with what and until when: a fingerprint of the address and the account's id
     * are still data of the person (arts. 5.2 and 13 GDPR).
     */
    private function log(PersonalDataErasedDTO $erased): string
    {
        $what = match (true) {
            ! $erased->ofAccount => 'address',
            $erased->addressLeftOut => 'account',
            default => 'both',
        };

        try {
            $day = $this->retention->period(RetentionPeriodKey::DataRequests)?->after($this->timezone->toDisplay(now()))->format('d/m/Y');
        } catch (RetentionPolicyUnavailableException) {
            // It is all erased by now: the answer goes without the day rather than not at all
            $day = null;
        }

        return __(self::TEXTS.($day === null ? 'log' : 'log_until'), ['what' => __(self::TEXTS.'log_what.'.$what), 'day' => $day ?? '']);
    }

    private function line(PersonalDataSourceErasureDTO $source): string
    {
        $until = $source->erasure->retainedUntil;

        return __(self::TEXTS.match (true) {
            ! $until instanceof CarbonImmutable => 'kept_without_end',
            $source->erasure->atLeast => 'kept_at_least_until',
            default => 'kept_until',
        }, [
            'what' => $source->label,
            'why' => (string) $source->erasure->retentionReason,
            'day' => $until?->format('d/m/Y') ?? '',
        ]);
    }
}
