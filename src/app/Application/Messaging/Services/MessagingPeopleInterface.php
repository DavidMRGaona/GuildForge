<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Application\Messaging\DTOs\PersonDTO;
use App\Domain\Messaging\ValueObjects\ConversationId;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The people a person could write to: found only by public name, and only among accounts whose
 * profile the writer can see (ProfileAccessRule) and who could receive a free conversation from
 * them. Answers never carry an account id, an account name or an email.
 */
interface MessagingPeopleInterface
{
    /**
     * At most MessagingRules::PEOPLE_SEARCH_LIMIT people; nobody for a too short query. With a
     * conversation, its participants are left out (adding people).
     *
     * @return list<PersonDTO>
     */
    public function search(Authenticatable $writer, string $query, ?ConversationId $conversation = null): array;

    /**
     * The person behind a profile address, when the writer could open a conversation with them.
     */
    public function byHandle(Authenticatable $writer, string $handle): ?PersonDTO;

    /**
     * Account ids of the people named by their addresses, in order, when every one of them could
     * receive a free conversation from the writer; null otherwise (one unknown address is as good
     * as one refused, so nobody learns which).
     *
     * @param  list<string>  $handles
     * @return list<string>|null
     */
    public function recipients(Authenticatable $writer, array $handles): ?array;
}
