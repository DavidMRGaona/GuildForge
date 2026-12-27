<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Legal\Text\LegalTextFingerprint;

/**
 * Everything a site keeps of its privacy policy (core#1286): the mode it is in, its own text, the last assembled
 * policy that was applied and the section the association adds to it. Each text is kept apart, so changing the
 * mode loses nothing. `inForce()` is the one rule of what the page shows.
 */
final readonly class PrivacyPolicyStateDTO
{
    /**
     * @param  bool  $chosen  whether somebody chose the mode (without it, PrivacyPolicyMode::of() decides)
     * @param  string  $appliedText  the assembled policy as it was applied, labels unfilled. Blank when it never was
     * @param  string  $addendum  the section of the association, at the end of the assembled policy
     * @param  bool  $published  the switch, whatever there is to show
     */
    public function __construct(
        public PrivacyPolicyMode $mode,
        public bool $chosen,
        public string $ownText,
        public string $appliedText,
        public string $addendum,
        public bool $published,
    ) {}

    public static function fromStored(?string $mode, ?string $ownText, ?string $appliedText, ?string $addendum, ?string $published): self
    {
        return new self(
            PrivacyPolicyMode::of($mode, (string) $ownText),
            PrivacyPolicyMode::tryFrom((string) $mode) instanceof PrivacyPolicyMode,
            (string) $ownText,
            (string) $appliedText,
            (string) $addendum,
            in_array((string) $published, ['1', 'true'], true),
        );
    }

    public function hasApplied(): bool
    {
        return ! LegalTextFingerprint::blank($this->appliedText);
    }

    public function hasOwnText(): bool
    {
        return ! LegalTextFingerprint::blank($this->ownText);
    }

    /**
     * Whether the assembled policy is what the page holds, published or not.
     */
    public function usesAssembled(): bool
    {
        return $this->mode === PrivacyPolicyMode::Assembled && $this->hasApplied();
    }

    /**
     * What the page holds: the last text applied or saved, never one put together now. With nothing to show (an own
     * text with no words, or nothing applied yet) the page is not published, whatever the switch says.
     */
    public function inForce(): LegalPageSnapshotDTO
    {
        if ($this->mode === PrivacyPolicyMode::Own) {
            return new LegalPageSnapshotDTO($this->ownText, $this->published && $this->hasOwnText(), kind: $this->mode->kind());
        }

        return new LegalPageSnapshotDTO($this->assembledText(), $this->published && $this->hasApplied(), kind: $this->mode->kind());
    }

    /**
     * The applied policy with the section of the association at the end. Blank when nothing was applied.
     */
    public function assembledText(): string
    {
        if (! $this->hasApplied()) {
            return '';
        }

        return LegalTextFingerprint::blank($this->addendum) ? $this->appliedText : rtrim($this->appliedText)."\n\n".$this->addendum;
    }

    public function applying(string $html): self
    {
        return new self(PrivacyPolicyMode::Assembled, true, $this->ownText, $html, $this->addendum, $this->published);
    }

    /**
     * Of everything kept, to know whether somebody changed any of it since a page was opened.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([$this->mode->value, $this->ownText, $this->appliedText, $this->addendum, $this->published]));
    }
}
