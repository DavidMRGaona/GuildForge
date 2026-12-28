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
     * @param  string  $text  fingerprint of the policy that would come out
     * @param  string  $composition  of what that policy is made of (AppliedPolicyComparison::composition())
     * @param  array<string, string>  $core  the parts of the core's text in that policy => fingerprint
     */
    public function __construct(
        public array $changes = [],
        public ?DateTimeImmutable $checkedAt = null,
        public array $waiting = [],
        public string $text = '',
        public string $composition = '',
        public array $core = [],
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
                (string) $data['text'],
                (string) $data['composition'],
                PolicyAssemblyOutput::coreTexts($data['core']),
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
            'text' => $this->text,
            'composition' => $this->composition,
            'core' => (object) $this->core,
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
     * What is known after another check. A change that may pass counts once it has been seen for a while. Until then what
     * was known of its module stays, and so does what a failure of a moment would make up: that a module whose copy
     * could not be read has no text, or, with no whole record, that the text is another.
     *
     * @param  list<PolicyChangeDTO>  $found
     * @param  array<string, string>  $core
     */
    public function after(array $found, DateTimeImmutable $now, int $waitSeconds, string $text, string $composition, array $core): self
    {
        $known = $this->keys();
        $waiting = [];
        $held = [];

        foreach ($found as $change) {
            $since = $this->waiting[$change->key()] ?? $now->getTimestamp();

            if ($change->mayPass() && ! in_array($change->key(), $known, true) && $since > $now->getTimestamp() - $waitSeconds) {
                $waiting[$change->key()] = $since;
                $held[] = $change->module;
            }
        }

        $isHeld = static fn (PolicyChangeDTO $change): bool => $change->module === null
            ? $change->kind === PolicyChangeKind::Unrecorded && $held !== []
            : in_array($change->module, $held, true);
        $changes = [];

        foreach ([...array_filter($found, static fn (PolicyChangeDTO $change): bool => ! $isHeld($change)), ...array_filter($this->changes, $isHeld)] as $change) {
            $changes[$change->key()] = $change;
        }

        return new self(array_values($changes), $now, $waiting, $text, $composition, $core);
    }

    /**
     * With a change of the core's text that is in none of its parts, instead of what was known of that text.
     */
    public function withSiteText(PolicyChangeDTO $siteText): self
    {
        $others = array_filter($this->changes, static fn (PolicyChangeDTO $change): bool => $change->kind !== PolicyChangeKind::SiteText);

        return new self([...array_values($others), $siteText], $this->checkedAt, $this->waiting, $this->text, $this->composition, $this->core);
    }

    /**
     * Whether it says anything the other does not, apart from when.
     */
    public function saysTheSameAs(self $other): bool
    {
        return [$this->keys(), $this->waiting, $this->text, $this->composition] === [$other->keys(), $other->waiting, $other->text, $other->composition];
    }
}
