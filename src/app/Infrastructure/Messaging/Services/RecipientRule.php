<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Messaging\Services\MessagingPreferencesInterface;
use App\Application\Profiles\Services\ProfileAccessRule;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Enums\WhoCanWrite;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Infrastructure\Profiles\Services\PublicProfileService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Who may open a free conversation or add people to one, and with whom (core#902, spec §4.3).
 *
 * Whoever writes needs the site to allow free conversations, a public name, and (when the site
 * allows only association members) to be one. Each recipient must be a person (never a bot), not
 * deactivated nor anonymized, with a public name and a public profile the writer may see
 * (ProfileAccessRule); a hidden profile or none at all is never found nor written to. When the
 * site allows only association members, both must be. Nobody who blocked the writer receives
 * anything from them, and each recipient's «Quién puede escribirme» (core#903) is respected: only
 * members for `association_members`, nobody for `nobody`. It fails closed: any failure leaves the
 * person out.
 */
final readonly class RecipientRule
{
    public function __construct(
        private ProfileAccessRule $profiles,
        private AssociationMembershipServiceInterface $membership,
        private MessagingBlocks $blocks,
        private MessagingPreferencesInterface $preferences,
        private LoggerInterface $logger,
        private MessagingRestrictions $restrictions,
    ) {}

    /**
     * Why the account may not open a free conversation or add people now; null when it may.
     */
    public function writerRefusal(UserModel $writer, MessagingOpenTo $openTo): ?string
    {
        if (! $openTo->allowsFreeConversations()) {
            return ConversationRefusedException::OFF;
        }

        // Private messages withdrawn by the moderation for a while count too (core#906)
        if ($writer->trashed() || $writer->anonymized_at !== null || $writer->bot_key !== null
            || $this->restrictions->isRestricted((string) $writer->id)) {
            return ConversationRefusedException::BARRED;
        }

        if (PublicName::isMissing($writer->display_name)) {
            return ConversationRefusedException::NO_PUBLIC_NAME;
        }

        if ($openTo === MessagingOpenTo::AssociationMembers && ! $this->isMember($writer)) {
            return ConversationRefusedException::MEMBERS_ONLY;
        }

        return null;
    }

    /**
     * The ids, among those given and in their order, of the people the writer may open a free
     * conversation with or add. The writer is never among them.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function eligibleAmong(UserModel $writer, array $userIds, MessagingOpenTo $openTo): array
    {
        try {
            return $this->eligible($writer, $userIds, $openTo);
        } catch (Throwable $e) {
            $this->logger->warning('Messaging recipients could not be checked', ['user_id' => $writer->id, 'exception' => $e::class]);

            return [];
        }
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string>
     */
    private function eligible(UserModel $writer, array $userIds, MessagingOpenTo $openTo): array
    {
        $userIds = array_values(array_diff(array_unique($userIds), [(string) $writer->id]));
        if ($userIds === [] || ! $openTo->allowsFreeConversations()) {
            return [];
        }

        // The default scopes leave out bots and deactivated accounts
        /** @var array<string, UserModel> $people */
        $people = UserModel::query()
            ->whereIn('id', $userIds)
            ->whereNull('anonymized_at')
            ->get()
            ->filter(static fn (UserModel $user): bool => ! PublicName::isMissing($user->display_name))
            ->keyBy('id')
            ->all();

        /** @var array<string, UserProfileModel> $rows */
        $rows = UserProfileModel::query()
            ->whereIn('user_id', array_keys($people))
            ->get(['user_id', 'handle', 'visibility'])
            ->keyBy('user_id')
            ->all();

        $described = [];
        foreach ($rows as $userId => $row) {
            $described[] = PublicProfileService::describe($row, $people[$userId]);
        }
        $visible = array_flip($this->profiles->visibleAmong($described, $writer));
        $candidates = array_values(array_filter($userIds, static fn (string $id): bool => isset($visible[$id], $people[$id])));
        $blockers = array_flip($this->blocks->blockersOf((string) $writer->id, $candidates));
        $preferences = $this->preferences->whoCanWriteAmong($candidates);
        $writerIsMember = null;

        $eligible = [];
        foreach ($candidates as $userId) {
            if (isset($blockers[$userId])) {
                continue;
            }

            $preference = $preferences[strtolower($userId)] ?? WhoCanWrite::Nobody;
            if ($preference === WhoCanWrite::Nobody) {
                continue;
            }

            if ($preference === WhoCanWrite::AssociationMembers && ! ($writerIsMember ??= $this->isMember($writer))) {
                continue;
            }

            if ($openTo === MessagingOpenTo::AssociationMembers && ! $this->isMember($people[$userId])) {
                continue;
            }

            $eligible[] = $userId;
        }

        return $eligible;
    }

    private function isMember(UserModel $user): bool
    {
        try {
            return $this->membership->isAssociationMember($user);
        } catch (Throwable $e) {
            $this->logger->warning('Association membership unreadable for messaging', ['user_id' => $user->id, 'exception' => $e::class]);

            return false;
        }
    }
}
