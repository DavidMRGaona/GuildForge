<?php

declare(strict_types=1);

namespace App\Application\Bots\Services;

use InvalidArgumentException;

/**
 * Changes the name and avatar of a bot (core#875): what the panel's «Bots» page saves. A bot's key and
 * label belong to its module and never change here. An interface of its own, apart from BotsInterface,
 * so test doubles modules keep of that one keep working.
 */
interface BotEditorInterface
{
    /** Where new bot avatars are stored, by year and month; the bots source of the media library claims it */
    public const string AVATAR_FOLDER = 'bots/';

    /**
     * Saves the bot's public name (null or blank: the site's name, read when shown) and its avatar (null:
     * none). An avatar it replaces or removes is let go of like any other stored image.
     *
     * @return bool false, changing nothing, when the account is not a bot (a person, unknown or malformed)
     *
     * @throws InvalidArgumentException when the avatar is a new path outside AVATAR_FOLDER (the one already
     *                                  stored is always kept)
     */
    public function update(string $accountId, ?string $name, ?string $avatarPath): bool;
}
