<?php

declare(strict_types=1);

namespace App\Application\PersonalData\DTOs;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * Whose data the administration works with (core#1059), as found when it was looked up: an account, with
 * its address only when it is verified, or an address that no account has proved to be its own. Like the
 * subject it holds, it is never serialized: whoever keeps it between requests looks the person up again.
 */
final readonly class PersonalDataTargetDTO
{
    /**
     * @param  string|null  $searchedAddress  the address it was looked up by; null when it was by account
     * @param  list<string>  $otherAccounts  accounts that name the address without having proved it is
     *                                       theirs: nothing of them is included
     * @param  bool  $addressUnreadable  the account's verified address cannot be read, so the subject has none
     */
    public function __construct(
        public PersonalDataSubject $subject,
        #[\SensitiveParameter] public ?string $searchedAddress,
        public array $otherAccounts = [],
        public bool $addressUnreadable = false,
    ) {}

    public function isAccount(): bool
    {
        return $this->subject->isAccount();
    }

    /** Whether it is still the same person, found the same way */
    public function isSameAs(self $other): bool
    {
        return $this->subject->userId() === $other->subject->userId()
            && $this->subject->email() === $other->subject->email();
    }
}
