<?php

declare(strict_types=1);

namespace App\Infrastructure\Search\Sources;

use App\Application\Profiles\DTOs\PublicProfileDTO;
use App\Application\Profiles\Services\ProfileAccessRule;
use App\Application\Search\Contracts\ChecksSearchHits;
use App\Application\Search\Contracts\IndexedSearchSourceInterface;
use App\Application\Search\DTOs\SearchDocumentDTO;
use App\Domain\Profiles\ProfileVisibility;
use App\Domain\Search\Enums\SearchAudience;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Infrastructure\Profiles\Services\PublicProfileService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Public profiles (core#984): found by their public name and their address, never by the account name,
 * the email or «Sobre mí». A profile is offered only while somebody other than its owner may see it
 * (a profile row, a public name, an account neither deactivated nor anonymized, a visibility other than
 * hidden), for exactly the audience its visibility allows: `public` for anybody, `members` for signed-in
 * people with no email left to verify, `association` for association members. Every result is checked
 * again when it is read with ProfileAccessRule and the person searching, so a stricter visibility, a lost
 * membership or a deactivated account never shows while the document waits to be refreshed. Their own
 * profile comes out for its owner as any other one.
 */
final readonly class ProfileSearchSource implements ChecksSearchHits, IndexedSearchSourceInterface
{
    public const string TYPE = 'profiles';

    public function __construct(
        private ProfileAccessRule $access,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return __('search.sources.profiles.label');
    }

    public function itemLabel(): string
    {
        return __('search.sources.profiles.item');
    }

    public function pastLabel(): ?string
    {
        return null;
    }

    public function document(string $id): ?SearchDocumentDTO
    {
        // Keys are uuids: anything else matches no row, and PostgreSQL rejects it in the query
        if (! Str::isUuid($id)) {
            return null;
        }

        $row = $this->searchable()->whereKey(strtolower($id))->first();

        return $row instanceof UserProfileModel ? $this->toDocument($row) : null;
    }

    /**
     * @return iterable<SearchDocumentDTO>
     */
    public function documents(): iterable
    {
        foreach ($this->searchable()->lazyById(100, 'user_id') as $row) {
            $document = $this->toDocument($row);

            if ($document instanceof SearchDocumentDTO) {
                yield $document;
            }
        }
    }

    /**
     * @param  non-empty-list<string>  $ids
     * @return list<string>
     */
    public function visibleSearchHits(array $ids, ?object $user): array
    {
        // Keys are uuids, stored in lower case: anything else matches no row, and PostgreSQL rejects it
        $uuids = array_values(array_unique(array_map(strtolower(...), array_filter($ids, Str::isUuid(...)))));
        if ($uuids === []) {
            return [];
        }

        $profiles = [];
        foreach ($this->searchable()->whereKey($uuids)->get() as $row) {
            $profile = $this->describe($row);

            if ($profile instanceof PublicProfileDTO) {
                $profiles[] = $profile;
            }
        }

        // Anything that is not an account searches as a guest
        return $this->access->visibleAmong($profiles, $user instanceof Authenticatable ? $user : null);
    }

    /**
     * The profiles that may be found: documents, full rebuilds and the check of results all read it.
     * The account comes with each row, deactivated ones included so describe() tells them apart; the
     * scope that leaves bots out stays.
     *
     * @return Builder<UserProfileModel>
     */
    private function searchable(): Builder
    {
        return UserProfileModel::query()
            ->whereIn('visibility', array_map(
                static fn (ProfileVisibility $visibility): string => $visibility->value,
                [ProfileVisibility::Public, ProfileVisibility::Members, ProfileVisibility::Association],
            ))
            ->whereHas('user', static function (Builder $account): void {
                $account->withoutTrashed()->whereNull('anonymized_at')->whereNotNull('display_name');
            })
            ->with('user');
    }

    /**
     * The profile as the profile page describes it, or null when nobody but its owner may see it.
     */
    private function describe(UserProfileModel $row): ?PublicProfileDTO
    {
        $owner = $row->user;

        if (! $owner instanceof UserModel) {
            return null;
        }

        $profile = PublicProfileService::describe($row, $owner);

        if ($profile->deactivated || $profile->anonymized || ! $profile->hasPublicName() || $profile->visibility === ProfileVisibility::Hidden) {
            return null;
        }

        return $profile;
    }

    /**
     * Exactly who ProfileAccessRule lets see the profile, never wider: the engine counts results by audience
     * alone (counts per tab, totals, suggestions), and the check of results only sees the page shown.
     */
    private function audienceOf(ProfileVisibility $visibility): SearchAudience
    {
        return match ($visibility) {
            ProfileVisibility::Public => SearchAudience::Public,
            ProfileVisibility::Members => SearchAudience::Authenticated,
            // Signed in, no email left to verify and an association member, as the resolver gives it
            ProfileVisibility::Association, ProfileVisibility::Hidden => SearchAudience::Members,
        };
    }

    private function toDocument(UserProfileModel $row): ?SearchDocumentDTO
    {
        $profile = $this->describe($row);

        if (! $profile instanceof PublicProfileDTO) {
            return null;
        }

        return new SearchDocumentDTO(
            id: $profile->userId,
            title: (string) $profile->shownPublicName(),
            // Only the public name and the address: never the account name, the email or «Sobre mí»
            body: '',
            url: route('profiles.show', $profile->handle, false),
            keywords: $profile->handle,
            audience: $this->audienceOf($profile->visibility),
        );
    }
}
