<?php

declare(strict_types=1);

namespace App\Infrastructure\Moderation;

use App\Application\Services\SettingsServiceInterface;

/**
 * Where somebody asks for a decision about them to be looked at again (core#1317): the address the terms of
 * the site name for it, or the one of its contact page. Null when the site gives none.
 */
final readonly class ReviewAddress
{
    private const array SETTINGS = ['legal_entity_email', 'contact_email'];

    public function __construct(private SettingsServiceInterface $settings) {}

    public function get(): ?string
    {
        foreach (self::SETTINGS as $key) {
            $address = $this->settings->get($key);

            if (is_string($address) && filter_var(trim($address), FILTER_VALIDATE_EMAIL) !== false) {
                return trim($address);
            }
        }

        return null;
    }
}
