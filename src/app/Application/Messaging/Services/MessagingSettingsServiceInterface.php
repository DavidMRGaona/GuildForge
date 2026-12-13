<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

use App\Domain\Messaging\Enums\MessagingOpenTo;

/**
 * Who may open free conversations on the site (setting `messaging_open_to`, `off` by default).
 * Reading fails closed: a setting that cannot be read is `off`.
 */
interface MessagingSettingsServiceInterface
{
    public const string SETTING_KEY = 'messaging_open_to';

    public function openTo(): MessagingOpenTo;

    public function save(MessagingOpenTo $openTo): void;
}
