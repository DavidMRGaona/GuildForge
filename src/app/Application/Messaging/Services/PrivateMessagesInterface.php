<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Application\Messaging\DTOs\EntryDTO;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\Exceptions\InvalidMessageException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * What a person does in their private conversations (core#902). Every method checks access again
 * through ConversationAccessInterface; people are named by their profile address, never by account
 * id. Nothing here runs while impersonating (EnsureMessagingIsAvailable answers first).
 */
interface PrivateMessagesInterface
{
    /**
     * Opens a free conversation with the people named by their profile addresses and writes its
     * first message.
     *
     * @param  list<string>  $handles
     *
     * @throws ConversationRefusedException
     * @throws InvalidMessageException
     */
    public function start(Authenticatable $author, ?string $title, array $handles, string $body): ConversationId;

    /**
     * @throws ConversationNotFoundException
     * @throws ConversationRefusedException
     * @throws InvalidMessageException
     */
    public function post(Authenticatable $author, ConversationId $conversation, string $body): EntryDTO;

    /**
     * Write in the conversation about a module's thing (core#905), opening it with the first message.
     * Only somebody the thing counts among its participants (as an account or a party member) may.
     *
     * @throws ConversationNotFoundException When the person does not take part, or nobody offers the type.
     * @throws ConversationRefusedException When they may not write now.
     * @throws InvalidMessageException When the text is blank or too long for the context.
     */
    public function postInContext(Authenticatable $author, string $type, string $contextId, string $body): EntryDTO;

    /**
     * Adds people to a free conversation; each one reads it from the start.
     *
     * @param  list<string>  $handles
     *
     * @throws ConversationNotFoundException
     * @throws ConversationRefusedException
     */
    public function addPeople(Authenticatable $actor, ConversationId $conversation, array $handles): void;

    /**
     * Leaves a free conversation; the last one out deletes it.
     *
     * @throws ConversationNotFoundException
     * @throws ConversationRefusedException
     */
    public function leave(Authenticatable $actor, ConversationId $conversation): void;

    /**
     * Empties one's own message, which stays as «Mensaje borrado».
     *
     * @throws ConversationNotFoundException
     * @throws ConversationRefusedException
     */
    public function deleteMessage(Authenticatable $actor, string $entryId): EntryDTO;

    /**
     * Marks entries read up to a number; it never goes back nor past the end.
     *
     * @throws ConversationNotFoundException
     */
    public function markRead(Authenticatable $reader, ConversationId $conversation, int $through): void;

    /**
     * Why the account may not open free conversations or add people now (a
     * ConversationRefusedException reason: the site's setting, a public name, membership); null
     * when it may.
     */
    public function startRefusal(Authenticatable $author): ?string;

    /**
     * New free conversations the account may still open today.
     */
    public function startsLeft(Authenticatable $author): int;
}
