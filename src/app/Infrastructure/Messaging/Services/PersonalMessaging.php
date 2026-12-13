<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\DTOs\BlockedPersonDTO;
use App\Application\Messaging\DTOs\PersonalMessagingDTO;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\MessagingPreferencesInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PersonalMessagingInterface;
use App\Application\Profiles\Services\ProfileAccessRule;
use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\Enums\WhoCanWrite;
use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Profiles\ValueObjects\ProfileHandle;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingConversationModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Infrastructure\Profiles\Services\PublicProfileService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Throwable;

final readonly class PersonalMessaging implements PersonalMessagingInterface
{
    /** Keys of the blocked list carry this purpose, so no other encrypted value passes for one */
    private const string KEY_PURPOSE = 'messaging-block:';

    public function __construct(
        private MessagingBlocks $blocks,
        private MessagingPreferencesInterface $preferences,
        private MessagingSettingsServiceInterface $settings,
        private ConversationAccessInterface $access,
        private MessagingPeopleDirectory $people,
        private ProfileAccessRule $profiles,
        private StringEncrypter $encrypter,
    ) {}

    public function settingsFor(Authenticatable $person): PersonalMessagingDTO
    {
        $id = (string) $person->getAuthIdentifier();
        $blockedIds = $this->blocks->blockedBy($id);
        $described = $this->people->describe($person, $blockedIds);

        $blocked = [];
        foreach ($blockedIds as $blockedId) {
            $shown = $described[$blockedId] ?? $this->people->erased();
            $blocked[] = new BlockedPersonDTO($shown->name, $shown->avatarUrl, $this->keyFor($blockedId));
        }

        return new PersonalMessagingDTO(
            whoCanWrite: $this->preferences->whoCanWriteOrFail($id)->value,
            siteOpenTo: $this->settings->openTo()->value,
            blocked: $blocked,
        );
    }

    public function savePreference(Authenticatable $person, WhoCanWrite $whoCanWrite): void
    {
        $this->preferences->save((string) $person->getAuthIdentifier(), $whoCanWrite);
    }

    public function blockByHandle(Authenticatable $blocker, string $handle): void
    {
        $target = $this->visibleOwner($blocker, $handle);
        if ($target === null) {
            throw ConversationRefusedException::because(ConversationRefusedException::UNAVAILABLE_PEOPLE);
        }

        $this->blocks->block((string) $blocker->getAuthIdentifier(), $target);
    }

    public function blockInConversation(Authenticatable $blocker, ConversationId $conversation): void
    {
        $blockerId = (string) $blocker->getAuthIdentifier();
        if (! $this->access->canRead($blockerId, $conversation)) {
            throw ConversationNotFoundException::make();
        }

        $other = $this->onlyOtherIn($blockerId, $conversation);
        if ($other === null) {
            throw ConversationRefusedException::because(ConversationRefusedException::NOT_FREE);
        }

        $this->blocks->block($blockerId, $other);
    }

    public function canBlockIn(Authenticatable $person, ConversationId $conversation): bool
    {
        $id = (string) $person->getAuthIdentifier();

        try {
            if (! $this->access->canRead($id, $conversation)) {
                return false;
            }

            $other = $this->onlyOtherIn($id, $conversation);

            return $other !== null && $this->blocks->blockedAmong($id, [$other]) === [];
        } catch (Throwable) {
            // Only whether to offer it: the thread shows without the option
            return false;
        }
    }

    /**
     * The other account of a free conversation between two; null for anything else.
     */
    private function onlyOtherIn(string $userId, ConversationId $conversation): ?string
    {
        $row = MessagingConversationModel::query()->find($conversation->value, ['id', 'kind']);
        $others = MessagingParticipantModel::query()
            ->where('conversation_id', $conversation->value)
            ->where('kind', ParticipantKind::Account->value)
            ->where('user_id', '!=', $userId)
            ->pluck('user_id')
            ->all();

        return $row instanceof MessagingConversationModel && $row->kind === ConversationKind::Free && count($others) === 1
            ? (string) $others[0]
            : null;
    }

    public function unblock(Authenticatable $blocker, string $target): void
    {
        $blockerId = (string) $blocker->getAuthIdentifier();
        $blockedId = $this->fromKey($target) ?? $this->ownerOf($target);
        if ($blockedId !== null) {
            $this->blocks->unblock($blockerId, $blockedId);
        }
    }

    /**
     * The account behind an address the viewer may see; never the viewer, a bot or an erased account.
     */
    private function visibleOwner(Authenticatable $viewer, string $handle): ?string
    {
        $row = UserProfileModel::query()->where('handle', ProfileHandle::normalise($handle))->first();
        $owner = $row === null ? null : UserModel::query()->find($row->user_id);
        if (! $row instanceof UserProfileModel || ! $owner instanceof UserModel || (string) $owner->id === (string) $viewer->getAuthIdentifier()) {
            return null;
        }

        $visible = $this->profiles->visibleAmong([PublicProfileService::describe($row, $owner)], $viewer);

        return $visible === [] ? null : (string) $owner->id;
    }

    private function ownerOf(string $handle): ?string
    {
        $owner = UserProfileModel::query()->where('handle', ProfileHandle::normalise($handle))->value('user_id');

        return $owner === null ? null : (string) $owner;
    }

    /**
     * An opaque key, safe in a URL path (base64url of the encrypted id), never the id itself.
     */
    private function keyFor(string $blockedId): string
    {
        return rtrim(strtr($this->encrypter->encryptString(self::KEY_PURPOSE.$blockedId), '+/', '-_'), '=');
    }

    private function fromKey(string $key): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $key) !== 1) {
            return null;
        }

        $encrypted = strtr($key, '-_', '+/');
        $encrypted .= str_repeat('=', (4 - strlen($encrypted) % 4) % 4);

        try {
            $value = $this->encrypter->decryptString($encrypted);
        } catch (DecryptException) {
            return null;
        }

        return str_starts_with($value, self::KEY_PURPOSE) ? substr($value, strlen(self::KEY_PURPOSE)) : null;
    }
}
