<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\DTOs;

/**
 * Which parts of an editable mail may be changed (core#1005). The main button is offered only
 * when it carries no signed link and is not what the mail is for.
 */
final readonly class EditableMailSlotsDTO
{
    public function __construct(
        public bool $subject,
        public bool $body,
        public bool $signOff,
        public bool $mainButton,
        public bool $extraButtons,
    ) {}
}
