<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Content;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Application\Mail\Content\MailContentFingerprint;
use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Domain\Mail\Content\ValueObjects\MailPlaceholderName;
use App\Domain\SiteBlocks\LinkTargetRule;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The association's content of an editable mail for one delivery (core#1005). Only slots the mail
 * still offers are used, and a slot naming a placeholder the mail no longer declares goes back to
 * the module's text. A button whose target does not resolve to a path of the site or a web address
 * is left out. Any failure answers «original» with a warning naming the mail and the exception's class.
 */
final readonly class EditableMailContent implements EditableMailContentInterface
{
    private const string WHOLE_MARKER = '/^\{\{\s*([a-z][a-z0-9_]*)\s*\}\}$/D';

    public function __construct(
        private EditableMailRegistryInterface $registry,
        private MailContentStoreInterface $store,
        private MailContentRenderer $renderer,
    ) {}

    public function for(string $key, array $values): ResolvedMailContentDTO
    {
        try {
            $mail = $this->registry->build($key);
            $document = $mail instanceof EditableMailInterface ? $this->store->find($key) : null;

            if (! $mail instanceof EditableMailInterface || ! $document instanceof MailContentDocument) {
                return ResolvedMailContentDTO::original();
            }

            return $this->apply($mail, $document, $values);
        } catch (Throwable $exception) {
            Log::warning('Editable mail content could not be read; the mail goes out with its original text.', [
                'mail_key' => $key,
                'exception' => $exception::class,
            ]);

            return ResolvedMailContentDTO::original();
        }
    }

    public function resolve(string $key, MailContentDocument $document, array $values): ResolvedMailContentDTO
    {
        try {
            $mail = $this->registry->build($key);

            return $mail instanceof EditableMailInterface ? $this->apply($mail, $document, $values) : ResolvedMailContentDTO::original();
        } catch (Throwable $exception) {
            Log::warning('Editable mail content could not be read; the mail goes out with its original text.', [
                'mail_key' => $key,
                'exception' => $exception::class,
            ]);

            return ResolvedMailContentDTO::original();
        }
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function apply(EditableMailInterface $mail, MailContentDocument $document, array $values): ResolvedMailContentDTO
    {
        $slots = $mail->slots();
        $declared = array_map(static fn (MailPlaceholderDTO $placeholder): string => $placeholder->name, $mail->placeholders());
        $links = MailContentFingerprint::linkNames($mail);
        $usable = static fn (string ...$texts): bool => array_diff(MailPlaceholderName::namesIn(implode("\n", $texts)), $declared) === [];

        $subject = $slots->subject && $document->subject !== null && $usable($document->subject)
            ? $this->renderer->line($document->subject, $values)
            : null;
        // A subject that came out blank (an empty value) goes back to the mail's own
        $subject = $subject === '' ? null : $subject;

        $body = $slots->body && $document->body !== null
            && $usable($document->body) && array_diff(MailContentDocument::mergeTagsIn($document->body), $declared) === []
            ? $this->renderer->block($document->body, $values)
            : null;

        $signOff = $slots->signOff && $document->signOff !== null && $usable($document->signOff)
            ? $this->renderer->paragraph($document->signOff, $values)
            : null;

        $mainButton = $slots->mainButton && $document->mainButton instanceof MailButton && $usable($document->mainButton->label, $document->mainButton->url)
            ? $this->button($document->mainButton, $values, $links)
            : null;

        $extraButtons = [];
        if ($slots->extraButtons) {
            foreach ($document->extraButtons as $button) {
                $resolved = $usable($button->label, $button->url) ? $this->button($button, $values, $links) : null;
                if ($resolved instanceof MailButton) {
                    $extraButtons[] = $resolved;
                }
            }
        }

        return new ResolvedMailContentDTO($subject, $body, $signOff, $mainButton, $extraButtons, customized: true);
    }

    /**
     * @param  array<string, string|null>  $values
     * @param  list<string>  $links
     */
    private function button(MailButton $button, array $values, array $links): ?MailButton
    {
        // Labels take no placeholders: Laravel repeats them unescaped in «can't click the button»
        if (MailPlaceholderName::namesIn($button->label) !== []) {
            return null;
        }

        $label = $this->renderer->line($button->label, $values);
        $target = trim($button->url);

        if (preg_match(self::WHOLE_MARKER, $target, $marker) === 1) {
            // A link placeholder's value comes from the module (route(), url()): http only on local sites
            $url = in_array($marker[1], $links, true) ? LinkTargetRule::normalize($values[$marker[1]] ?? null, allowInsecure: true) : null;
        } else {
            $url = str_contains($target, '{{') ? null : LinkTargetRule::normalize($target);
        }

        if ($label === '' || $url === null) {
            return null;
        }

        return new MailButton($label, str_starts_with($url, '/') ? url($url) : $url);
    }
}
