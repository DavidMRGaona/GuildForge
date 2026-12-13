<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Messaging\DTOs\PersonDTO;
use App\Application\Messaging\Services\MessagingPeopleInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Domain\Messaging\Enums\ParticipantKind;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Profiles\ValueObjects\ProfileHandle;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingParticipantModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * People search and addresses for messaging. Searches only `display_name`, never the account name or
 * email, and keeps only people RecipientRule lets the writer write to.
 */
final readonly class MessagingPeople implements MessagingPeopleInterface
{
    public function __construct(
        private RecipientRule $rule,
        private MessagingSettingsServiceInterface $settings,
        private MessagingPeopleDirectory $directory,
    ) {}

    public function search(Authenticatable $writer, string $query, ?ConversationId $conversation = null): array
    {
        $query = trim((string) preg_replace('/\s+/u', ' ', $query));
        if (! $writer instanceof UserModel || mb_strlen($query) < MessagingRules::PEOPLE_SEARCH_MIN_LENGTH) {
            return [];
        }

        $openTo = $this->settings->openTo();
        if ($this->rule->writerRefusal($writer, $openTo) !== null) {
            return [];
        }

        $query = mb_strtolower(mb_substr($query, 0, MessagingRules::PEOPLE_SEARCH_MAX_LENGTH));
        $pattern = '%'.addcslashes($query, '\\%_').'%';
        $excluded = [(string) $writer->id];
        if ($conversation instanceof ConversationId) {
            $excluded = [...$excluded, ...$this->participantIds($conversation)];
        }

        // Prefix matches first; fetch more than shown, since the rule leaves some out
        $candidates = UserModel::query()
            ->whereNull('anonymized_at')
            ->whereNotNull('display_name')
            ->whereNotIn('id', $excluded)
            ->whereRaw("LOWER(display_name) LIKE ? ESCAPE '\\'", [$pattern])
            ->orderByRaw("CASE WHEN LOWER(display_name) LIKE ? ESCAPE '\\' THEN 0 ELSE 1 END", [addcslashes($query, '\\%_').'%'])
            ->orderBy('display_name')
            ->limit(MessagingRules::PEOPLE_SEARCH_LIMIT * 3)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        $eligible = array_slice($this->rule->eligibleAmong($writer, array_values($candidates), $openTo), 0, MessagingRules::PEOPLE_SEARCH_LIMIT);

        return $this->people($writer, $eligible);
    }

    public function byHandle(Authenticatable $writer, string $handle): ?PersonDTO
    {
        $ids = $writer instanceof UserModel ? $this->recipients($writer, [$handle]) : null;

        return $ids === null ? null : ($this->people($writer, $ids)[0] ?? null);
    }

    public function recipients(Authenticatable $writer, array $handles): ?array
    {
        if (! $writer instanceof UserModel || $handles === []) {
            return null;
        }

        $normalised = array_values(array_unique(array_map(ProfileHandle::normalise(...), $handles)));

        /** @var array<string, string> $owners handle => user id */
        $owners = UserProfileModel::query()
            ->whereIn('handle', $normalised)
            ->pluck('user_id', 'handle')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        if (count($owners) !== count($normalised)) {
            return null;
        }

        $ids = array_map(static fn (string $handle): string => $owners[$handle], $normalised);
        $eligible = $this->rule->eligibleAmong($writer, $ids, $this->settings->openTo());

        return count($eligible) === count($ids) ? $ids : null;
    }

    /**
     * @param  list<string>  $userIds  people the writer may see and write to
     * @return list<PersonDTO>
     */
    private function people(Authenticatable $writer, array $userIds): array
    {
        $people = $this->directory->describe($writer, $userIds);

        return array_values(array_filter(
            array_map(static fn (string $id): ?PersonDTO => $people[$id] ?? null, $userIds),
            static fn (?PersonDTO $person): bool => $person instanceof PersonDTO && $person->handle !== null,
        ));
    }

    /**
     * @return list<string>
     */
    private function participantIds(ConversationId $conversation): array
    {
        return array_values(MessagingParticipantModel::query()
            ->where('conversation_id', $conversation->value)
            ->where('kind', ParticipantKind::Account->value)
            ->pluck('user_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
