<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Application\Services\UserServiceInterface;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

/**
 * What becomes of the articles of an account that is anonymized, asked the same in every dialog that does
 * it: they stay with the anonymous name, or go to somebody else.
 */
final class ArticlesOfAnonymized
{
    private const string TEXTS = 'filament.users.actions.anonymizeModal.';

    public static function count(string $userId): int
    {
        return app(UserServiceInterface::class)->countUserContent($userId)['articles'];
    }

    /**
     * Nothing to ask when there are none.
     *
     * @return list<Radio|Select>
     */
    public static function fields(string $userId): array
    {
        if (self::count($userId) === 0) {
            return [];
        }

        return [
            Radio::make('content_action')
                ->label(__(self::TEXTS.'contentActionLabel'))
                ->options([
                    'transfer' => __(self::TEXTS.'transfer'),
                    'anonymize' => __(self::TEXTS.'keepAnonymized'),
                ])
                ->default('anonymize')
                ->required()
                ->live(),
            Select::make('transfer_to_user_id')
                ->label(__(self::TEXTS.'transferTo'))
                ->options(static fn (): array => UserModel::query()
                    ->whereNull('anonymized_at')
                    ->whereKeyNot($userId)
                    ->orderBy('name')
                    ->get(['id', 'name', 'display_name'])
                    ->mapWithKeys(static fn (UserModel $user): array => [(string) $user->id => PublicName::orAccountName($user->display_name, $user->name)])
                    ->all())
                ->searchable()
                ->required()
                ->visible(static fn (Get $get): bool => $get('content_action') === 'transfer'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  of the dialog
     * @return string|null the account that gets them; null to leave them where they are
     */
    public static function receiver(array $data): ?string
    {
        $receiver = $data['transfer_to_user_id'] ?? null;

        return ($data['content_action'] ?? null) === 'transfer' && is_string($receiver) ? $receiver : null;
    }
}
