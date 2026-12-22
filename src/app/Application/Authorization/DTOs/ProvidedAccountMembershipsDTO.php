<?php

declare(strict_types=1);

namespace App\Application\Authorization\DTOs;

use App\Application\Authorization\DTOs\Concerns\NeverStoresAccounts;
use App\Domain\Authorization\Enums\AssociationMembershipStatus;
use JsonSerializable;

/**
 * What the module keeping the members register answers about some accounts on a day (core#1022): a
 * status for each account it was asked about and for no other. An account no record of the register
 * is linked to is NotMember, said so: one left out is a broken answer, since it would hide a mistake.
 *
 * Building it never throws: the reader checks it with brokenRule(). Dumping it hides the accounts, and
 * it refuses to be serialized or turned into JSON.
 */
final readonly class ProvidedAccountMembershipsDTO implements JsonSerializable
{
    use NeverStoresAccounts;

    /** @var array<string, AssociationMembershipStatus> account id (lower case) => status */
    public array $statuses;

    /**
     * @param  array<string, AssociationMembershipStatus>  $statuses  account id => status
     * @param  bool  $approximate  whether the register can only tell that day roughly
     */
    public function __construct(
        #[\SensitiveParameter]
        array $statuses,
        public bool $approximate = false,
    ) {
        $this->statuses = array_change_key_case($statuses);
    }

    /**
     * @param  list<string>  $asked  in lower case
     * @return string|null the rule it breaks (snake_case), null when it is right
     */
    public function brokenRule(array $asked): ?string
    {
        $asked = array_fill_keys($asked, true);

        foreach ($this->statuses as $status) {
            // @phpstan-ignore instanceof.alwaysTrue (what a provider breaking the contract could answer)
            if (! $status instanceof AssociationMembershipStatus) {
                return 'not_a_status';
            }
        }

        return match (true) {
            array_diff_key($this->statuses, $asked) !== [] => 'unasked_account',
            array_diff_key($asked, $this->statuses) !== [] => 'missing_account',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'statuses' => sprintf('[%d hidden]', count($this->statuses)),
            'approximate' => $this->approximate,
        ];
    }
}
