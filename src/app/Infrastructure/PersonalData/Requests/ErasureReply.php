<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Requests;

use App\Application\PersonalData\DTOs\PersonalDataErasedDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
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
    ) {}

    public function for(PersonalDataErasedDTO $erased): string
    {
        $toReview = array_filter($erased->kept, static fn (PersonalDataSourceErasureDTO $source): bool => $source->erasure->needsReview);
        $kept = array_diff_key($erased->kept, $toReview);
        $modules = [
            ...$this->moduleLabels->of([...$erased->modules->inactive, ...$erased->modules->undeclared]),
            ...$erased->modules->uninstalled,
        ];
        $pending = [
            ...array_map(static fn (PersonalDataSourceErasureDTO $source): string => $source->label.'.', $toReview),
            ...array_map(static fn (string $module): string => __(self::TEXTS.'module', ['module' => $module]), $modules),
            ...($erased->addressLeftOut ? [__(self::TEXTS.'address_left_out')] : []),
            ...($erased->otherAccounts > 0 ? [trans_choice(self::TEXTS.'other_accounts', $erased->otherAccounts)] : []),
        ];

        return implode("\n\n", array_filter([
            __(self::TEXTS.($pending === [] ? 'done' : 'done_partly'), [
                'site' => $this->branding->siteName(),
                'day' => $this->timezone->format(now(), 'd/m/Y'),
            ]),
            $kept === [] ? null : implode("\n", [__(self::TEXTS.'kept'), ...array_map($this->line(...), $kept)]),
            $pending === [] ? null : implode("\n", [
                __(self::TEXTS.'review'),
                ...array_map(static fn (string $what): string => __(self::TEXTS.'review_line', ['what' => $what]), $pending),
            ]),
            // Told above already when something was done before with this person
            in_array(DataRequestsPersonalDataSource::KEY, array_map(static fn (PersonalDataSourceErasureDTO $source): string => $source->key, $kept), true) ? null : __(self::TEXTS.'log'),
            __(self::TEXTS.'complain'),
        ]));
    }

    private function line(PersonalDataSourceErasureDTO $source): string
    {
        $until = $source->erasure->retainedUntil;

        return __(self::TEXTS.($until instanceof CarbonImmutable ? 'kept_until' : 'kept_without_end'), [
            'what' => $source->label,
            'why' => (string) $source->erasure->retentionReason,
            'day' => $until?->format('d/m/Y') ?? '',
        ]);
    }
}
