<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\Contracts\ConversationContextInterface;
use App\Application\Messaging\DTOs\ConversationContextDTO;
use App\Application\Messaging\Services\ConversationContextRegistryInterface;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Domain\SiteBlocks\LinkTargetRule;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * The contexts of conversations as the core asks them (core#905), each built once per request or job
 * (bound scoped). Every question fails closed: a type nobody offers now (a disabled module), an
 * exception or a malformed answer reads as closed, undescribed or unknown, and is warned once a day
 * by type and question, an exception only by its class.
 */
final class ConversationContexts
{
    /** @var array<string, ConversationContextInterface|null> */
    private array $instances = [];

    private readonly DailyWarnings $warnings;

    public function __construct(
        private readonly ConversationContextRegistryInterface $registry,
        private readonly Container $container,
    ) {
        $this->warnings = new DailyWarnings(
            'messaging:warned:',
            fn (): Cache => $this->container->make(Cache::class),
        );
    }

    public function isAvailable(string $type): bool
    {
        return $this->instance($type) instanceof ConversationContextInterface;
    }

    public function label(string $type): ?string
    {
        $label = $this->ask($type, 'label', static fn (ConversationContextInterface $context): string => $context->label());

        return is_string($label) && trim($label) !== '' ? trim($label) : null;
    }

    /**
     * Who takes part now; null when it cannot be opened (nobody, a malformed list or a failure).
     *
     * @return list<ParticipantRef>|null
     */
    public function participants(string $type, string $contextId): ?array
    {
        $refs = $this->ask($type, 'participants', static fn (ConversationContextInterface $context): array => $context->participants($contextId));
        if (! is_array($refs) || $refs === []) {
            return null;
        }

        $unique = [];
        /** @var array<mixed> $refs a module's answer, checked rather than trusted */
        foreach ($refs as $ref) {
            if (! $ref instanceof ParticipantRef) {
                $this->warnings->warn('context|'.$type.'|participants_type', 'A conversation context gave a participant that is not a ParticipantRef; nothing is opened.', ['type' => $type]);

                return null;
            }
            $unique[(string) $ref] = $ref;
        }

        return array_values($unique);
    }

    /** Whether it takes messages now; null when the module cannot say (gone or failing). */
    public function isOpen(string $type, string $contextId): ?bool
    {
        $failed = false;
        $open = $this->ask($type, 'is_open', static fn (ConversationContextInterface $context): bool => $context->isOpen($contextId), $failed);

        return $failed ? null : $open === true;
    }

    public function describe(string $type, string $contextId, string $viewerId): ?ConversationContextDTO
    {
        $described = $this->ask($type, 'describe', static fn (ConversationContextInterface $context): ?ConversationContextDTO => $context->describe($contextId, $viewerId));
        if (! $described instanceof ConversationContextDTO) {
            return null;
        }

        // Only a site path or https: anything else is shown without a link
        return new ConversationContextDTO($described->title, LinkTargetRule::normalize($described->url));
    }

    public function mailCategory(string $type, ParticipantRef $recipient): ?string
    {
        $category = $this->ask($type, 'mail_category', static fn (ConversationContextInterface $context): string => $context->mailCategory($recipient));

        return is_string($category) && $category !== '' ? $category : null;
    }

    public function maxBodyLength(string $type): int
    {
        $length = $this->ask($type, 'max_body_length', static fn (ConversationContextInterface $context): int => $context->maxBodyLength());

        return is_int($length) && $length > 0 ? min($length, MessagingRules::MAX_BODY_LENGTH) : MessagingRules::MAX_BODY_LENGTH;
    }

    /** Messages a conversation takes; null for no limit. A failing answer reads as no room left. */
    public function maxMessages(string $type): ?int
    {
        $failed = false;
        $limit = $this->ask($type, 'max_messages', static fn (ConversationContextInterface $context): ?int => $context->maxMessages(), $failed);
        if ($failed) {
            return 0;
        }

        return is_int($limit) ? max(0, $limit) : null;
    }

    public function closedReasonLabel(string $type, string $reason): ?string
    {
        $label = $this->ask($type, 'closed_reason', static fn (ConversationContextInterface $context): ?string => $context->closedReasonLabel($reason));

        return is_string($label) && trim($label) !== '' ? trim($label) : null;
    }

    /**
     * @template T
     *
     * @param  callable(ConversationContextInterface): T  $question
     * @return T|null
     */
    private function ask(string $type, string $what, callable $question, bool &$failed = false): mixed
    {
        $context = $this->instance($type);
        if (! $context instanceof ConversationContextInterface) {
            $failed = true;

            return null;
        }

        try {
            return $question($context);
        } catch (Throwable $exception) {
            $failed = true;
            $this->warnings->warn('context|'.$type.'|'.$what, 'A conversation context failed; its conversation is read-only for now.', [
                'type' => $type,
                'question' => $what,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function instance(string $type): ?ConversationContextInterface
    {
        if (array_key_exists($type, $this->instances)) {
            return $this->instances[$type];
        }

        $class = $this->registry->classFor($type);
        try {
            $context = $class === null ? null : $this->container->make($class);
        } catch (Throwable) {
            $context = null;
        }

        return $this->instances[$type] = $context instanceof ConversationContextInterface ? $context : null;
    }
}
