<?php

declare(strict_types=1);

namespace App\Infrastructure\Bots;

use App\Application\Bots\Services\BotEditorInterface;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Saves through the model, so the image it lets go of is released (DeletesCloudinaryImages) and the media
 * library refreshes the bot's usage; the observers that act for people skip bots.
 */
final class EloquentBotEditor implements BotEditorInterface
{
    public function update(string $accountId, ?string $name, ?string $avatarPath): bool
    {
        if (! Str::isUuid($accountId)) {
            return false;
        }

        return DB::transaction(function () use ($accountId, $name, $avatarPath): bool {
            $bot = UserModel::query()->withBots()->withTrashed()
                ->whereKey(strtolower($accountId))
                ->whereNotNull('bot_key')
                ->lockForUpdate()
                ->first();

            if (! $bot instanceof UserModel) {
                return false;
            }

            $avatar = $this->avatar($avatarPath, $bot->avatar_public_id);

            $bot->forceFill([
                'display_name' => $this->name($name),
                'avatar_public_id' => $avatar,
            ])->save();

            return true;
        });
    }

    /**
     * Null when blank (spaces of any kind): the site's name. Cut to the column, never refused.
     */
    private function name(?string $name): ?string
    {
        if (PublicName::isMissing($name)) {
            return null;
        }

        return mb_substr(trim((string) $name), 0, PublicName::MAX_LENGTH);
    }

    /**
     * The stored avatar stays wherever it is (the one an adopted account brought along); a new one must
     * be one the page uploaded, under the bots folder.
     */
    private function avatar(?string $path, ?string $stored): ?string
    {
        $path = $path === null ? '' : trim($path);

        if ($path === '') {
            return null;
        }

        if ($path === $stored) {
            return $stored;
        }

        $inFolder = str_starts_with($path, self::AVATAR_FOLDER)
            && strlen($path) > strlen(self::AVATAR_FOLDER)
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\')
            && ! str_ends_with($path, '/');

        if (! $inFolder) {
            throw new InvalidArgumentException('A new bot avatar must be stored under '.self::AVATAR_FOLDER);
        }

        return $path;
    }
}
