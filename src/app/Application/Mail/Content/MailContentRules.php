<?php

declare(strict_types=1);

namespace App\Application\Mail\Content;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Domain\Mail\Content\ValueObjects\MailPlaceholderName;
use App\Domain\SiteBlocks\LinkTargetRule;

/**
 * What the panel accepts as the content of an editable mail (core#1005): only the slots the mail
 * offers, only the placeholders it declares, bounded lengths, and buttons whose target is a link
 * placeholder, a path of the site or an https address. A concrete class, so doubles of the
 * services keep working.
 */
final class MailContentRules
{
    public const int MAX_SUBJECT = 150;

    public const int MAX_BODY = 20_000;

    public const int MAX_SIGN_OFF = 300;

    public const int MAX_BUTTON_LABEL = 60;

    private const string WHOLE_MARKER = '/^\{\{\s*([a-z][a-z0-9_]*)\s*\}\}$/D';

    /**
     * Field => message, in the form's order: `subject`, `body`, `sign_off`, `main_button[.label|.url]`,
     * `extra_buttons[.<n>.label|.<n>.url]`. Empty when the document can be saved.
     *
     * @return array<string, string>
     */
    public function errors(EditableMailInterface $mail, MailContentDocument $document): array
    {
        $slots = $mail->slots();
        $declared = array_map(static fn (MailPlaceholderDTO $placeholder): string => $placeholder->name, $mail->placeholders());
        $links = MailContentFingerprint::linkNames($mail);
        $errors = [];

        $this->text($errors, 'subject', $document->subject, $slots->subject, self::MAX_SUBJECT, $declared);

        // A mail always has a subject: an empty one would go out blank
        if ($slots->subject && $document->subject !== null && trim($document->subject) === '' && ! isset($errors['subject'])) {
            $errors['subject'] = $this->message('subject_required');
        }

        if ($document->body !== null) {
            if (! $slots->body) {
                $errors['body'] = $this->notOffered();
            } elseif (($unknown = $this->unknown([...MailPlaceholderName::namesIn($document->body), ...MailContentDocument::mergeTagsIn($document->body)], $declared)) !== []) {
                $errors['body'] = $this->unknownMessage($unknown);
            } elseif (mb_strlen($document->body) > self::MAX_BODY) {
                $errors['body'] = $this->message('too_long', ['max' => self::MAX_BODY]);
            }
        }

        $this->text($errors, 'sign_off', $document->signOff, $slots->signOff, self::MAX_SIGN_OFF, $declared);

        if ($document->mainButton instanceof MailButton) {
            if ($slots->mainButton) {
                $this->button($errors, 'main_button', $document->mainButton, $links);
            } else {
                $errors['main_button'] = $this->notOffered();
            }
        }

        if ($document->extraButtons !== []) {
            if ($slots->extraButtons) {
                foreach ($document->extraButtons as $index => $button) {
                    $this->button($errors, 'extra_buttons.'.$index, $button, $links);
                }
            } else {
                $errors['extra_buttons'] = $this->notOffered();
            }
        }

        return $errors;
    }

    /**
     * Whether a button target is acceptable for a mail declaring these link placeholders.
     *
     * @param  list<string>  $linkNames
     */
    public static function isValidTarget(string $url, array $linkNames): bool
    {
        $url = trim($url);

        if (preg_match(self::WHOLE_MARKER, $url, $marker) === 1) {
            return in_array($marker[1], $linkNames, true);
        }

        return ! str_contains($url, '{{') && LinkTargetRule::normalize($url) !== null;
    }

    /**
     * @param  array<string, string>  $errors
     * @param  list<string>  $declared
     */
    private function text(array &$errors, string $field, ?string $value, bool $offered, int $max, array $declared): void
    {
        if ($value === null) {
            return;
        }

        if (! $offered) {
            $errors[$field] = $this->notOffered();
        } elseif (($unknown = $this->unknown(MailPlaceholderName::namesIn($value), $declared)) !== []) {
            $errors[$field] = $this->unknownMessage($unknown);
        } elseif (mb_strlen($value) > $max) {
            $errors[$field] = $this->message('too_long', ['max' => $max]);
        }
    }

    /**
     * @param  array<string, string>  $errors
     * @param  list<string>  $links
     */
    private function button(array &$errors, string $field, MailButton $button, array $links): void
    {
        if (trim($button->label) === '') {
            $errors[$field.'.label'] = $this->message('label_required');
        } elseif (MailPlaceholderName::namesIn($button->label) !== []) {
            // Laravel repeats the label, unescaped and as Markdown, in «can't click the button»: only the panel's own text
            $errors[$field.'.label'] = $this->message('label_placeholders');
        } elseif (mb_strlen($button->label) > self::MAX_BUTTON_LABEL) {
            $errors[$field.'.label'] = $this->message('too_long', ['max' => self::MAX_BUTTON_LABEL]);
        }

        if (! self::isValidTarget($button->url, $links)) {
            $errors[$field.'.url'] = $this->message('invalid_target');
        }
    }

    /**
     * @param  list<string>  $used
     * @param  list<string>  $declared
     * @return list<string>
     */
    private function unknown(array $used, array $declared): array
    {
        return array_values(array_unique(array_diff($used, $declared)));
    }

    /**
     * @param  list<string>  $names
     */
    private function unknownMessage(array $names): string
    {
        return $this->message('unknown_placeholder', [
            'names' => implode(', ', array_map(static fn (string $name): string => '{{'.$name.'}}', $names)),
        ]);
    }

    private function notOffered(): string
    {
        return $this->message('slot_not_offered');
    }

    /**
     * @param  array<string, string|int>  $replace
     */
    private function message(string $key, array $replace = []): string
    {
        $message = __('filament.mail_content.errors.'.$key, $replace);

        return is_string($message) ? $message : $key;
    }
}
