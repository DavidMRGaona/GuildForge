<?php

declare(strict_types=1);

namespace App\Domain\Mail\Content;

/**
 * A button of an editable mail (core#1005): its label and its target, both as written in the panel.
 * The target is a link placeholder (`{{renew_url}}`), a path of the site or an https address.
 */
final readonly class MailButton
{
    public function __construct(
        public string $label,
        public string $url,
    ) {}

    /**
     * @return array{label: string, url: string}
     */
    public function toArray(): array
    {
        return ['label' => $this->label, 'url' => $this->url];
    }

    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! is_string($data['label'] ?? null) || ! is_string($data['url'] ?? null)) {
            return null;
        }

        return new self($data['label'], $data['url']);
    }
}
