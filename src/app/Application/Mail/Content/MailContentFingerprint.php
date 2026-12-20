<?php

declare(strict_types=1);

namespace App\Application\Mail\Content;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;

/**
 * What an editable mail offered when its content was saved (core#1005): its default texts and the
 * names of its placeholders. When a module update changes either, the panel asks to review the
 * customized content; labels and order do not count.
 */
final class MailContentFingerprint
{
    public static function of(EditableMailInterface $mail): string
    {
        $names = array_map(static fn (MailPlaceholderDTO $placeholder): string => $placeholder->name, $mail->placeholders());
        sort($names);

        return hash('sha256', json_encode([
            MailContentDocument::VERSION,
            $mail->defaultSubject(),
            $mail->defaultBody(),
            $mail->defaultSignOff(),
            $mail->defaultMainButton()?->toArray(),
            $names,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function matches(EditableMailInterface $mail, MailContentDocument $document): bool
    {
        return hash_equals(self::of($mail), $document->fingerprint);
    }

    /** @return list<string> */
    public static function linkNames(EditableMailInterface $mail): array
    {
        return array_values(array_map(
            static fn (MailPlaceholderDTO $placeholder): string => $placeholder->name,
            array_filter($mail->placeholders(), static fn (MailPlaceholderDTO $placeholder): bool => $placeholder->isLink),
        ));
    }

    private function __construct() {}
}
