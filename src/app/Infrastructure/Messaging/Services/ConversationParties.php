<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\Contracts\ConversationPartyInterface;
use App\Application\Messaging\Services\ConversationPartyRegistryInterface;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Messaging\ValueObjects\ParticipantRef;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * The parties of context conversations as the core reads them (core#905), remembered for the
 * request or job (bound scoped). Each party class is built once per scope. Members are people only:
 * bots, deactivated and anonymized accounts are left out. A party nobody offers now, or one that
 * throws, has no members and no label: nobody of it reads, writes or is told anything.
 */
final class ConversationParties
{
    /** @var array<string, ConversationPartyInterface|null> type => instance */
    private array $instances = [];

    /** @var array<string, list<string>> «type|id» => members */
    private array $members = [];

    /** @var array<string, list<ParticipantRef>> user id => parties */
    private array $partiesOf = [];

    /** @var array<string, string|null> «type|id» => label */
    private array $labels = [];

    private readonly DailyWarnings $warnings;

    public function __construct(
        private readonly ConversationPartyRegistryInterface $registry,
        private readonly Container $container,
    ) {
        $this->warnings = new DailyWarnings(
            'messaging:warned:',
            fn (): Cache => $this->container->make(Cache::class),
        );
    }

    /**
     * The people that form the party now.
     *
     * @return list<string>
     */
    public function members(string $type, string $id): array
    {
        $key = $type.'|'.$id;

        return $this->members[$key] ??= $this->people($this->ask($type, 'members', static fn (ConversationPartyInterface $party): array => $party->members($id)) ?? []);
    }

    public function isMember(string $userId, string $type, string $id): bool
    {
        return in_array(strtolower($userId), $this->members($type, $id), true);
    }

    /**
     * Every party, of every type offered now, the account belongs to.
     *
     * @return list<ParticipantRef>
     */
    public function partiesOf(string $userId): array
    {
        $userId = strtolower($userId);
        if (isset($this->partiesOf[$userId])) {
            return $this->partiesOf[$userId];
        }

        $types = $this->registry->types();
        // No module offers parties: nothing to ask on every page (the header's counter reads this)
        if ($types === []) {
            return $this->partiesOf[$userId] = [];
        }

        $refs = [];
        foreach ($types as $type) {
            /** @var array<mixed> $ids a module's answer, checked rather than trusted */
            $ids = $this->ask($type, 'parties_of', static fn (ConversationPartyInterface $party): array => $party->partiesOf($userId)) ?? [];
            foreach ($ids as $id) {
                if (! is_string($id)) {
                    continue;
                }
                $ref = ParticipantRef::tryFromString('party:'.$type.':'.$id);
                // Only the parties that really count the account now
                if ($ref instanceof ParticipantRef && $this->isMember($userId, $type, $ref->id)) {
                    $refs[(string) $ref] = $ref;
                }
            }
        }

        return $this->partiesOf[$userId] = array_values($refs);
    }

    /** How it signs before the other side; null when the party cannot be read. */
    public function label(string $type, string $id): ?string
    {
        $key = $type.'|'.$id;
        if (array_key_exists($key, $this->labels)) {
            return $this->labels[$key];
        }

        return $this->labels[$key] = $this->askLabel($type, $id);
    }

    private function askLabel(string $type, string $id): ?string
    {
        $label = $this->ask($type, 'label', static fn (ConversationPartyInterface $party): string => $party->label($id));
        if (! is_string($label)) {
            return null;
        }

        $label = trim((string) preg_replace(['/\s+/u', '/[\p{Cc}\p{Cf}]/u'], [' ', ''], $label));

        return $label === '' ? null : mb_substr($label, 0, 120);
    }

    /**
     * The members who get notices by mail: only people who are members now.
     *
     * @return list<string>
     */
    public function noticeRecipients(string $type, string $id): array
    {
        /** @var array<mixed> $chosen */
        $chosen = $this->ask($type, 'notice_recipients', static fn (ConversationPartyInterface $party): array => $party->noticeRecipients($id)) ?? [];
        $normalised = array_filter(array_map(static fn (mixed $user): ?string => is_string($user) ? ActivityIdentifierRule::userId($user) : null, $chosen));

        return array_values(array_intersect($this->members($type, $id), $normalised));
    }

    /**
     * @template T
     *
     * @param  callable(ConversationPartyInterface): T  $question
     * @return T|null
     */
    private function ask(string $type, string $what, callable $question): mixed
    {
        $party = $this->instance($type);
        if (! $party instanceof ConversationPartyInterface) {
            return null;
        }

        try {
            return $question($party);
        } catch (Throwable $exception) {
            $this->warnings->warn('party|'.$type.'|'.$what, 'A conversation party failed; it has no members for now.', [
                'type' => $type,
                'question' => $what,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function instance(string $type): ?ConversationPartyInterface
    {
        if (array_key_exists($type, $this->instances)) {
            return $this->instances[$type];
        }

        $class = $this->registry->classFor($type);
        try {
            $party = $class === null ? null : $this->container->make($class);
        } catch (Throwable) {
            $party = null;
        }

        return $this->instances[$type] = $party instanceof ConversationPartyInterface ? $party : null;
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    private function people(array $ids): array
    {
        $normalised = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): ?string => is_string($id) ? ActivityIdentifierRule::userId($id) : null,
            $ids,
        ))));
        if ($normalised === []) {
            return [];
        }

        // The scope leaves bots out, and deactivated accounts are not found
        return array_values(UserModel::query()
            ->whereKey($normalised)
            ->whereNull('anonymized_at')
            ->pluck('id')
            ->map(static fn (mixed $id): string => strtolower((string) $id))
            ->all());
    }
}
