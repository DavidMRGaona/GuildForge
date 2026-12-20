<?php

declare(strict_types=1);

namespace App\Domain\Mail\Content;

use App\Domain\Mail\Content\ValueObjects\MailPlaceholderName;
use JsonException;

/**
 * What the association changed in one editable mail (core#1005), stored as versioned JSON. In every
 * slot `null` means «the mail's own text» and `''` means «left empty on purpose»; a stored document
 * exists only while the mail is customized. Reading is tolerant: anything unreadable or of another
 * version is no document, so the mail goes out as the module wrote it.
 */
final readonly class MailContentDocument
{
    public const int VERSION = 1;

    public const int MAX_EXTRA_BUTTONS = 2;

    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private const string MERGE_TAG = '/<span\b[^>]*\bdata-type="mergeTag"[^>]*>/i';

    private const string MERGE_TAG_ID = '/\bdata-id="([a-z][a-z0-9_]*)"/';

    /** @var list<MailButton> */
    public array $extraButtons;

    /**
     * @param  list<MailButton>  $extraButtons
     * @param  string  $fingerprint  The mail's defaults and placeholders when it was saved (MailContentFingerprint)
     */
    public function __construct(
        public ?string $subject,
        public ?string $body,
        public ?string $signOff,
        public ?MailButton $mainButton,
        array $extraButtons,
        public string $fingerprint,
    ) {
        $this->extraButtons = array_slice($extraButtons, 0, self::MAX_EXTRA_BUTTONS);
    }

    public static function fromJson(mixed $stored): ?self
    {
        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            $data = json_decode($stored, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data) || array_is_list($data) || ($data['version'] ?? null) !== self::VERSION) {
            return null;
        }

        $extra = is_array($data['extra_buttons'] ?? null) ? $data['extra_buttons'] : [];

        return new self(
            subject: self::text($data['subject'] ?? null),
            body: self::text($data['body'] ?? null),
            signOff: self::text($data['sign_off'] ?? null),
            mainButton: MailButton::fromArray($data['main_button'] ?? null),
            extraButtons: array_values(array_filter(array_map(MailButton::fromArray(...), $extra))),
            fingerprint: self::text($data['fingerprint'] ?? null) ?? '',
        );
    }

    /** The same document with another block, for moving its images (editor text source) */
    public function withBody(?string $body): self
    {
        return new self($this->subject, $body, $this->signOff, $this->mainButton, $this->extraButtons, $this->fingerprint);
    }

    public function toJson(): string
    {
        return json_encode([
            'version' => self::VERSION,
            'subject' => $this->subject,
            'body' => $this->body,
            'sign_off' => $this->signOff,
            'main_button' => $this->mainButton?->toArray(),
            'extra_buttons' => array_map(static fn (MailButton $button): array => $button->toArray(), $this->extraButtons),
            'fingerprint' => $this->fingerprint,
        ], self::JSON_FLAGS);
    }

    /**
     * Every placeholder the document uses, in plain text markers and in the block's merge tags, sorted.
     *
     * @return list<string>
     */
    public function placeholdersUsed(): array
    {
        $texts = [$this->subject ?? '', $this->body ?? '', $this->signOff ?? ''];

        foreach ([$this->mainButton, ...$this->extraButtons] as $button) {
            if ($button instanceof MailButton) {
                $texts[] = $button->label;
                $texts[] = $button->url;
            }
        }

        $names = MailPlaceholderName::namesIn(implode("\n", $texts));
        $names = [...$names, ...self::mergeTagsIn($this->body ?? '')];
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /**
     * The ids of the merge tags in an editor's HTML.
     *
     * @return list<string>
     */
    public static function mergeTagsIn(string $html): array
    {
        preg_match_all(self::MERGE_TAG, $html, $tags);
        $names = [];

        foreach ($tags[0] as $tag) {
            if (preg_match(self::MERGE_TAG_ID, $tag, $id) === 1) {
                $names[] = $id[1];
            }
        }

        return array_values(array_unique($names));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
