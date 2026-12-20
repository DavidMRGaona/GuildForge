<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\DTOs;

use App\Domain\Mail\Content\MailButton;

/**
 * The content of an editable mail for one delivery (core#1005), placeholders already replaced,
 * values escaped in the blocks (subject and labels are plain text) and button targets absolute. `null` means «the mail's own text»: the mail puts what it always did.
 * Extra buttons only add; none means none.
 */
final readonly class ResolvedMailContentDTO
{
    /**
     * @param  list<MailButton>  $extraButtons
     */
    public function __construct(
        public ?string $subject = null,
        public ?MailContentBlock $body = null,
        public ?MailContentBlock $signOff = null,
        public ?MailButton $mainButton = null,
        public array $extraButtons = [],
        public bool $customized = false,
    ) {}

    /** Nothing changed: the mail goes out as its module wrote it */
    public static function original(): self
    {
        return new self;
    }
}
