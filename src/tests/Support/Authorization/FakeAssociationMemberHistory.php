<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Application\Authorization\DTOs\AccountMembershipsDTO;
use App\Application\Authorization\DTOs\MemberMovementDTO;
use App\Application\Authorization\Services\AssociationMemberHistoryInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use App\Domain\Authorization\Enums\MemberHistoryGap;
use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use App\Domain\Authorization\ValueObjects\MembershipPeriod;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The association member history for tests of the modules that show it (core#1022). Bind it over
 * AssociationMemberHistoryInterface and say what it knows:
 *
 *     $history = new FakeAssociationMemberHistory;
 *     $history->member($ana->id, from: '2026-01-15', until: '2026-06-30')->unknown($luis->id);
 *     $history->movement = MemberMovementDTO::known(10, 3, 2, 11, …);
 *
 * Any other account is not a member. `gap` makes every account unknown, and `failure` makes it throw
 * (an AssociationMemberHistoryUnavailableException for the real case). It keeps what it was asked.
 */
final class FakeAssociationMemberHistory implements AssociationMemberHistoryInterface
{
    public MemberMovementDTO $movement;

    /** @var list<array{day: string, accounts: list<string>}> */
    public array $askedMembers = [];

    /** @var list<array{period: MembershipPeriod, bands: AgeBands|null}> */
    public array $askedMovements = [];

    /** @var array<string, FakeRegisterMember> */
    private array $members = [];

    /** @var array<string, true> */
    private array $unknown = [];

    public function __construct(
        public AssociationMemberCountSource $source = AssociationMemberCountSource::Role,
        public bool $approximate = true,
        public ?MemberHistoryGap $gap = null,
        public ?Throwable $failure = null,
    ) {
        $this->movement = MemberMovementDTO::unknown(MemberHistoryGap::NotConfigured);
    }

    public function member(string $accountId, string $from = '1900-01-01', ?string $until = null): self
    {
        $this->members[strtolower($accountId)] = new FakeRegisterMember(
            MembershipDay::fromString($from),
            $until === null ? null : MembershipDay::fromString($until),
        );

        return $this;
    }

    public function unknown(string $accountId): self
    {
        $this->unknown[strtolower($accountId)] = true;

        return $this;
    }

    public function membersOn(MembershipDay $day, array $accountIds): AccountMembershipsDTO
    {
        // Read as the reader does: in lower case, each once, anything that is not an account id ignored
        $accountIds = array_values(array_unique(array_map(strtolower(...), array_filter($accountIds, Str::isUuid(...)))));
        $this->askedMembers[] = ['day' => $day->value, 'accounts' => $accountIds];

        // As the reader does, so a consumer that does not split its list finds out in its tests
        if (count($accountIds) > self::MAX_ACCOUNTS) {
            throw new InvalidArgumentException('Too many accounts asked about at once.');
        }

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        if ($this->gap instanceof MemberHistoryGap) {
            // Only a history that does not reach back has a source: nobody was asked otherwise
            return AccountMembershipsDTO::unknown($accountIds, $this->gap, $this->gap === MemberHistoryGap::BeforeHistory ? $this->source : null);
        }

        $statuses = [];
        foreach ($accountIds as $accountId) {
            $statuses[$accountId] = match (true) {
                isset($this->unknown[$accountId]) => AssociationMembershipStatus::Unknown,
                isset($this->members[$accountId]) && $this->members[$accountId]->isMemberOn($day) => AssociationMembershipStatus::Member,
                default => AssociationMembershipStatus::NotMember,
            };
        }

        return AccountMembershipsDTO::known($statuses, $this->source, $this->approximate);
    }

    public function movement(MembershipPeriod $period, ?AgeBands $bands = null): MemberMovementDTO
    {
        $this->askedMovements[] = ['period' => $period, 'bands' => $bands];

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->movement;
    }
}
