<?php

declare(strict_types=1);

namespace App\Application\Messaging\Contracts;

/**
 * A group of accounts that takes part in context conversations as one (core#905): «the direction
 * of a campaign». Registered with ModuleServiceProvider::registerConversationParties(). Its members
 * read and write as the party, and the other side never learns which account wrote.
 *
 * Members are read at each moment: a new member reads the whole history, one who leaves reads
 * nothing more. The core leaves bots, deactivated and anonymized accounts out of every list, and a
 * party that throws has no members.
 */
interface ConversationPartyInterface
{
    /** `<module>.<thing>` («game-tables.campaign-direction»), starting with the module's name. */
    public function type(): string;

    /**
     * The accounts that form the party now (UUIDs).
     *
     * @return list<string>
     */
    public function members(string $partyId): array;

    /**
     * The parties of this type the account belongs to now (for the inbox and the counters).
     *
     * @return list<string>
     */
    public function partiesOf(string $userId): array;

    /** How it signs before the other side («La dirección de la campaña»). */
    public function label(string $partyId): string;

    /**
     * Which members get the notices by **mail** (the bell and push go to every member); usually
     * members().
     *
     * @return list<string>
     */
    public function noticeRecipients(string $partyId): array;
}
