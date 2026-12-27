<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Domain\Legal\Enums\PolicyChangeKind;
use App\Domain\Legal\Enums\PolicyGapReason;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * What the last check of the applied privacy policy noted, as it is stored (core#1287): no text. Notes that cannot be
 * read are no notes, and the next check writes them again.
 *
 * @internal
 */
final readonly class AppliedPolicyReviewNotes
{
    /**
     * @param  list<PolicyChangeDTO>  $changes
     * @param  array<string, int>  $waiting  key of a change that may pass => when it was first seen
     */
    public function __construct(
        public array $changes = [],
        public ?DateTimeImmutable $checkedAt = null,
        public array $waiting = [],
    ) {}

    public static function read(mixed $stored): self
    {
        try {
            $data = json_decode((string) $stored, true, flags: JSON_THROW_ON_ERROR);

            return new self(
                array_map(static fn (array $change): PolicyChangeDTO => new PolicyChangeDTO(
                    PolicyChangeKind::from($change['kind']),
                    $change['fingerprint'],
                    $change['module'],
                    $change['reason'] === null ? null : PolicyGapReason::from($change['reason']),
                ), array_values($data['changes'])),
                new DateTimeImmutable($data['checked_at']),
                array_map(intval(...), $data['waiting']),
            );
        } catch (Throwable) {
            return new self;
        }
    }

    public function encode(): string
    {
        return json_encode([
            'checked_at' => $this->checkedAt?->format(DateTimeInterface::ATOM),
            'changes' => array_map(static fn (PolicyChangeDTO $change): array => [
                'kind' => $change->kind->value,
                'module' => $change->module,
                'reason' => $change->reason?->value,
                'fingerprint' => $change->fingerprint,
            ], $this->changes),
            'waiting' => $this->waiting,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(static fn (PolicyChangeDTO $change): string => $change->key(), $this->changes);
    }

    /**
     * What is known after another check. A change that may pass counts once it has been seen for a while, and until then
     * what was known of its module stays.
     *
     * @param  list<PolicyChangeDTO>  $found
     */
    public function after(array $found, DateTimeImmutable $now, int $waitSeconds): self
    {
        $known = $this->keys();
        $changes = [];
        $waiting = [];
        $held = [];

        foreach ($found as $change) {
            $key = $change->key();
            $since = $this->waiting[$key] ?? $now->getTimestamp();

            if ($change->mayPass() && ! in_array($key, $known, true) && $since > $now->getTimestamp() - $waitSeconds) {
                $waiting[$key] = $since;
                $held[] = $change->module;
            } else {
                $changes[$key] = $change;
            }
        }

        foreach ($this->changes as $change) {
            if ($change->module !== null && in_array($change->module, $held, true)) {
                $changes[$change->key()] ??= $change;
            }
        }

        return new self(array_values($changes), $now, $waiting);
    }
}
