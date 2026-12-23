<?php

declare(strict_types=1);

namespace App\Infrastructure\Media\Sources;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Profile pictures: tracked so they count as used, but never listed in the library nor linked.
 */
final class AvatarMediaSource extends EloquentColumnMediaSource
{
    /** Folders of the profile pictures: avatars/, and users/ for those of the profile page before core#1176 */
    public const array FOLDERS = ['avatars/', 'users/'];

    public function type(): string
    {
        return 'avatars';
    }

    public function label(): string
    {
        return __('filament.media_library.sources.avatars');
    }

    public function folders(): array
    {
        return self::FOLDERS;
    }

    public function excludedSubfolders(): array
    {
        return [];
    }

    public function hidden(): bool
    {
        return true;
    }

    protected function modelClass(): string
    {
        return UserModel::class;
    }

    protected function column(): string
    {
        return 'avatar_public_id';
    }

    protected function role(): string
    {
        return __('filament.media_library.roles.avatar');
    }

    protected function titleOf(Model $record): string
    {
        return (string) $record->getAttribute('name');
    }

    /**
     * An anonymized account has no picture: a path it was given back (a form opened before, say) is no
     * use of the file, or it would stay published for ever (core#1092).
     *
     * @return Builder<Model>
     */
    protected function query(): Builder
    {
        return parent::query()->whereNull('anonymized_at');
    }

    /**
     * People only: the bots source names the avatars of bots (core#875). usesFile() keeps the base query,
     * so a bot's avatar under these folders still counts as used.
     *
     * @return Builder<Model>
     */
    protected function usagesQuery(): Builder
    {
        return parent::usagesQuery()->whereNull('bot_key');
    }

    protected function editUrlOf(Model $record, object $user): ?string
    {
        return null;
    }
}
