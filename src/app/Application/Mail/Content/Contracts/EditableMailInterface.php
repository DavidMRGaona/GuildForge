<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\Contracts;

use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * A mail whose content the association may change from the panel (core#1005). The core and the
 * modules register these classes (`registerEditableMails()`); the mail itself asks
 * EditableMailContentInterface for its content when it is built and keeps its own text wherever
 * nothing was changed. Lines carrying data (dates, amounts, signed links) are never slots.
 *
 * Built again for every request or job that needs it: keep no state between calls.
 */
interface EditableMailInterface
{
    /** `<module>.<mail>` (`core.<mail>` for the core); it names the stored content, so it never changes */
    public function key(): string;

    /** What the panel calls it, e.g. «Recordatorio de renovación» */
    public function label(): string;

    /** When it is sent and to whom, for the panel */
    public function description(): string;

    /**
     * What the text may name, written `{{name}}` in plain fields and as merge tags in the block.
     *
     * @return list<MailPlaceholderDTO>
     */
    public function placeholders(): array;

    /** Which parts of the mail may be changed */
    public function slots(): EditableMailSlotsDTO;

    /** The subject as the mail writes it, with `{{name}}` markers */
    public function defaultSubject(): string;

    /**
     * The generic lines the association's block replaces, as editor HTML with merge tags
     * (`<span data-type="mergeTag" data-id="name"></span>`); '' when the block only adds.
     */
    public function defaultBody(): string;

    /** The closing line as the mail writes it, with `{{name}}` markers; '' when it has none */
    public function defaultSignOff(): string;

    /** The main button as the mail draws it; required when slots() offers the main button */
    public function defaultMainButton(): ?MailButton;

    /**
     * The versions of the mail people receive (an account or only an address, named or anonymous),
     * id => label, for the preview; [] when there is only one.
     *
     * @return array<string, string>
     */
    public function variants(): array;

    /**
     * The whole mail with sample data, built as the queue worker builds it, with this unsaved
     * document instead of the stored one (null: the original text), for the panel's preview and
     * its test mail. The mail resolves it with EditableMailContentInterface::resolve().
     */
    public function preview(?MailContentDocument $document, ?string $variant): MailMessage;
}
