<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyChangeDTO;
use App\Domain\Legal\Enums\PolicyChangeKind;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * What somebody put aside when they kept the applied privacy policy, as it is stored (core#1287): the changes there were
 * and the policy that would have come out, by its fingerprint and that of what it was made of. One that cannot be read
 * is none, so the notice comes back.
 *
 * @internal
 */
final readonly class KeptAppliedPolicy
{
    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $core  the parts of the core's text there were => fingerprint
     */
    public function __construct(
        public array $keys = [],
        public ?DateTimeImmutable $at = null,
        private string $text = '',
        private string $composition = '',
        private array $core = [],
    ) {}

    public static function read(mixed $stored): self
    {
        try {
            $data = json_decode((string) $stored, true, flags: JSON_THROW_ON_ERROR);

            return new self(array_values(array_map(strval(...), $data['keys'])), new DateTimeImmutable($data['at']), (string) $data['text'], (string) $data['composition'], PolicyAssemblyOutput::coreTexts($data['core']));
        } catch (Throwable) {
            return new self;
        }
    }

    public function encode(): string
    {
        return json_encode([
            'at' => $this->at?->format(DateTimeInterface::ATOM),
            'keys' => $this->keys,
            'text' => $this->text,
            'composition' => $this->composition,
            'core' => (object) $this->core,
        ], JSON_THROW_ON_ERROR);
    }

    public function with(AppliedPolicyReviewNotes $notes, DateTimeImmutable $at): self
    {
        return new self(array_values(array_unique([...$this->keys, ...$notes->keys()])), $at, $notes->text, $notes->composition, $notes->core);
    }

    /**
     * Whether everything noted was put aside.
     */
    public function covers(AppliedPolicyReviewNotes $notes): bool
    {
        return $notes->changes !== [] && array_diff($notes->keys(), $this->keys) === [];
    }

    /**
     * A change of the core's own text that the comparison with the applied policy does not see, because it came after what
     * was put aside: another order, with the policy made of the same, or a part the applied one had not. One told and not
     * put aside yet goes on being told when what the policy is made of changes too. When in doubt it is told again.
     */
    public function siteTextSince(AppliedPolicyReviewNotes $before, AppliedPolicyReviewNotes $now): ?PolicyChangeDTO
    {
        if (! $this->at instanceof DateTimeImmutable) {
            return null;
        }

        if ($this->composition === $now->composition) {
            return $this->text === $now->text ? null : new PolicyChangeDTO(PolicyChangeKind::SiteText, $now->text);
        }

        // The list says it already
        if ($this->newSiteText($now) instanceof PolicyChangeDTO) {
            return null;
        }

        $changed = array_diff_assoc(array_intersect_key($now->core, $this->core), $this->core);

        return $changed === [] ? $this->newSiteText($before) : new PolicyChangeDTO(PolicyChangeKind::SiteText, hash('sha256', (string) json_encode($changed)));
    }

    private function newSiteText(AppliedPolicyReviewNotes $notes): ?PolicyChangeDTO
    {
        return array_find($notes->changes, fn (PolicyChangeDTO $change): bool => $change->kind === PolicyChangeKind::SiteText && ! in_array($change->key(), $this->keys, true));
    }

    /**
     * The same put aside, for the policy that would come out now: when there is less than there was and nothing new, what
     * comes after is compared with this one.
     */
    public function following(AppliedPolicyReviewNotes $now): self
    {
        return new self($this->keys, $this->at, $now->text, $now->composition, $now->core);
    }

    public function isOf(AppliedPolicyReviewNotes $now): bool
    {
        return $this->composition === $now->composition && $this->text === $now->text;
    }
}
