<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\DTOs\PersonDTO;
use App\Application\Profiles\Services\ProfileAccessRule;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Infrastructure\Profiles\Services\PublicProfileService;
use App\Infrastructure\Seo\CloudinaryImageUrlBuilder;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Turns account ids into people as one viewer sees them: public name and avatar, and the profile
 * address only when the viewer may see that profile. One query for accounts and one for profiles
 * per call. Bots never take part, so the scope that leaves them out stays.
 */
final readonly class MessagingPeopleDirectory
{
    public const int AVATAR_SIZE = 96;

    public function __construct(
        private ProfileAccessRule $profiles,
        private CloudinaryImageUrlBuilder $images,
    ) {}

    /**
     * People keyed by account id. An id with no account left (deleted for good) is missing: show it
     * as an erased account.
     *
     * @param  list<string>  $userIds
     * @return array<string, PersonDTO>
     */
    public function describe(Authenticatable $viewer, array $userIds): array
    {
        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) {
            return [];
        }

        /** @var array<string, UserModel> $users */
        $users = UserModel::withTrashed()
            ->whereIn('id', $userIds)
            ->get(['id', 'display_name', 'avatar_public_id', 'deleted_at', 'anonymized_at'])
            ->keyBy('id')
            ->all();

        /** @var array<string, UserProfileModel> $rows */
        $rows = UserProfileModel::query()
            ->whereIn('user_id', array_keys($users))
            ->get(['user_id', 'handle', 'visibility'])
            ->keyBy('user_id')
            ->all();

        $described = [];
        foreach ($rows as $userId => $row) {
            if (isset($users[$userId])) {
                $described[] = PublicProfileService::describe($row, $users[$userId]);
            }
        }
        $visible = array_flip($this->profiles->visibleAmong($described, $viewer));

        $people = [];
        foreach ($users as $userId => $user) {
            $people[$userId] = $this->person($user, isset($visible[$userId]) ? ($rows[$userId]->handle ?? null) : null);
        }

        return $people;
    }

    public function erased(): PersonDTO
    {
        return new PersonDTO(__('messaging.people.erased'), null, null, erased: true);
    }

    private function person(UserModel $user, ?string $handle): PersonDTO
    {
        if ($user->anonymized_at !== null) {
            return $this->erased();
        }

        return new PersonDTO(
            name: PublicName::isMissing($user->display_name) ? __('messaging.people.unnamed') : trim((string) $user->display_name),
            avatarUrl: $user->avatar_public_id === null ? null : $this->images->avatar($user->avatar_public_id, self::AVATAR_SIZE),
            handle: $handle,
        );
    }
}
