<?php

declare(strict_types=1);

namespace App\Application\Messaging\Contracts;

use App\Application\Messaging\DTOs\ConversationContextDTO;
use App\Domain\Messaging\ValueObjects\ParticipantRef;

/**
 * A kind of thing a module lets people talk about privately (core#905): «a request to join a
 * campaign». Registered with ModuleServiceProvider::registerConversationContexts(); the core keeps
 * one conversation per thing, opens it with the first message and stores and draws everything.
 *
 * The thing decides who takes part, never whoever writes first. Every method may throw: the core
 * then leaves the conversation read-only, shows «Conversación no disponible» and tells nobody.
 */
interface ConversationContextInterface
{
    /** `<module>.<thing>` (the rules of site block keys, starting with the module's name); stable for ever. */
    public function type(): string;

    /** The kind of thing, translated («Solicitud de campaña»). */
    public function label(): string;

    /**
     * Who takes part in the conversation about the thing now: accounts and parties. Asked only when
     * the conversation is opened; an empty list or an exception opens nothing.
     *
     * @return list<ParticipantRef>
     */
    public function participants(string $contextId): array;

    /** Whether people may still write (the request is still pending). Asked on every write. */
    public function isOpen(string $contextId): bool;

    /**
     * How the person sees it: a title («Tu solicitud a «La tumba»») and the link to the thing's page.
     * It only presents: whoever reads is decided by taking part, never here. Null shows «Conversación
     * no disponible» with no link, and the conversation is still read.
     */
    public function describe(string $contextId, string $viewerId): ?ConversationContextDTO;

    /** The module's registered mail category for notices to that participant. */
    public function mailCategory(ParticipantRef $recipient): string;

    /** Characters per message, at most MessagingRules::MAX_BODY_LENGTH. */
    public function maxBodyLength(): int;

    /** Messages per conversation; null for no limit. */
    public function maxMessages(): ?int;

    /** The text of a closing reason the module gave to close() («La solicitud se aceptó»); null if unknown. */
    public function closedReasonLabel(string $reason): ?string;
}
