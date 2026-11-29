<?php

declare(strict_types=1);

namespace App\Filament\Media\Sources;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Bots\Services\BotEditorInterface;
use App\Application\Media\Contracts\ShowsMediaPreviews;
use App\Application\Media\DTOs\MediaUsageDTO;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Filament\Pages\BotsPage;
use App\Infrastructure\Media\Sources\EloquentColumnMediaSource;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The avatars of bots (core#875), uploaded from the «Bots» page under `bots/<Y>/<m>/`. Public images of
 * authors, so the library shows them; titled by the bot's label, which its module gives and never changes.
 * A bot's avatar stored elsewhere (the one an adopted account brought along) is named here too: the
 * avatars source leaves bots out of its usages.
 */
final class BotAvatarMediaSource extends EloquentColumnMediaSource implements ShowsMediaPreviews
{
    public const string TYPE = 'core.bot-avatar';

    public function __construct(
        MediaFileIdResolverInterface $resolver,
        private readonly AuthorizationServiceInterface $authorization,
    ) {
        parent::__construct($resolver);
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return __('filament.media_library.sources.bot_avatars');
    }

    public function folders(): array
    {
        return [BotEditorInterface::AVATAR_FOLDER];
    }

    public function excludedSubfolders(): array
    {
        return [];
    }

    /**
     * @return list<MediaUsageDTO>
     */
    public function usagesFor(string $recordId): array
    {
        // The key is an account id: PostgreSQL rejects a malformed uuid instead of finding nothing
        return Str::isUuid($recordId) ? parent::usagesFor(strtolower($recordId)) : [];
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

    /**
     * Only bots. The avatars source still counts every account's avatar, bots included, before a file
     * is deleted, so nothing a person uses is ever taken for unused.
     *
     * @return Builder<Model>
     */
    protected function query(): Builder
    {
        return parent::query()->whereNotNull('bot_key');
    }

    protected function titleOf(Model $record): string
    {
        return (string) $record->getAttribute('name');
    }

    protected function editUrlOf(Model $record, object $user): ?string
    {
        return $this->authorization->can($user, BotsPage::PERMISSION) ? BotsPage::getUrl() : null;
    }
}
