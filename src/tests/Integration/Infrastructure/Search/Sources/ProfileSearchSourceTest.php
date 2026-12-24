<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Search\Sources;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Search\DTOs\SearchDocumentDTO;
use App\Application\Search\DTOs\SiteSearchQueryDTO;
use App\Application\Search\DTOs\SiteSearchResultDTO;
use App\Application\Search\Services\SearchAudienceResolverInterface;
use App\Application\Search\Services\SearchSourceRegistryInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Profiles\ProfileVisibility;
use App\Domain\Search\Enums\SearchAudience;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use App\Infrastructure\Search\Jobs\RefreshSearchDocumentJob;
use App\Infrastructure\Search\Persistence\Eloquent\Models\SearchDocumentModel;
use App\Infrastructure\Search\Search\DatabaseSiteSearch;
use App\Infrastructure\Search\Sources\ProfileSearchSource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Public profiles in the site search (core#984): only the public name and the address, found by whoever
 * the profile page would show them to. The test queue is "sync", so the after-commit refresh runs inside
 * the test.
 */
final class ProfileSearchSourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_is_a_core_source_of_profiles(): void
    {
        $types = array_map(
            static fn ($source): string => $source->type(),
            $this->app->make(SearchSourceRegistryInterface::class)->indexedSources(),
        );

        $this->assertContains('profiles', $types);
        $this->assertSame('profiles', $this->source()->type());
        $this->assertNull($this->source()->pastLabel());
    }

    public function test_the_document_holds_only_the_public_name_and_the_address(): void
    {
        $owner = $this->owner('Ana Pérez', ProfileVisibility::Public, [
            'name' => 'Cuenta Secreta',
            'email' => 'secreta@example.org',
        ]);
        UserProfileModel::query()->whereKey($owner->id)->update(['bio' => 'Texto privado de la biografía']);

        $document = $this->source()->document($owner->id);

        $this->assertInstanceOf(SearchDocumentDTO::class, $document);
        $handle = $this->handleOf($owner);
        $this->assertSame((string) $owner->id, $document->id);
        $this->assertSame('Ana Pérez', $document->title);
        $this->assertSame($handle, $document->keywords);
        $this->assertSame('/miembros/'.$handle, $document->url);
        $this->assertSame('', $document->body);
        $this->assertNull($document->meta);
        $this->assertNull($document->imagePublicId);
        $this->assertSame(SearchAudience::Public, $document->audience);

        $stored = json_encode([$document->title, $document->body, $document->keywords, $document->meta, $document->url]);
        $this->assertStringNotContainsString('Secreta', (string) $stored);
        $this->assertStringNotContainsString('secreta@', (string) $stored);
        $this->assertStringNotContainsString('biografía', (string) $stored);
    }

    public function test_the_audience_is_exactly_who_may_see_the_profile(): void
    {
        $members = $this->owner('Berta', ProfileVisibility::Members);
        $association = $this->owner('Carla', ProfileVisibility::Association);

        // The engine counts by audience alone: a wider one would count profiles the check later hides
        $this->assertSame(SearchAudience::Authenticated, $this->source()->document($members->id)?->audience);
        $this->assertSame(SearchAudience::Members, $this->source()->document($association->id)?->audience);
    }

    public function test_an_association_profile_is_never_counted_for_somebody_who_is_not_a_member(): void
    {
        $this->owner('Zorbalina Quetzal', ProfileVisibility::Association);
        $partner = UserModel::factory()->create();
        $outsider = UserModel::factory()->create();
        $this->associationMembers([(string) $partner->id]);

        $result = $this->search('zorbalina', $outsider, ['events', 'profiles']);
        $this->assertSame([], $result->hits);
        $this->assertArrayNotHasKey('profiles', $result->counts);
        $this->assertSame(0, $result->total);
        // Not even from another tab
        $this->assertArrayNotHasKey('profiles', $this->search('zorbalina', $outsider, ['events', 'profiles'], 'events')->counts);
        $this->actingAs($outsider)->getJson('/buscar/sugerencias?q=zorbalina')->assertOk()->assertJson(['results' => [], 'total' => 0]);

        $this->assertSame(['profiles' => 1], $this->search('zorbalina', $partner, ['events', 'profiles'], 'events')->counts);
        $this->actingAs($partner)->getJson('/buscar/sugerencias?q=zorbalina')->assertOk()->assertJson(['total' => 1]);
    }

    public function test_somebody_who_must_verify_the_email_neither_finds_nor_counts_members_profiles(): void
    {
        $this->owner('Zorbalina Quetzal', ProfileVisibility::Members);
        $unverified = UserModel::factory()->create();
        $emails = Mockery::mock(EmailVerificationPolicyInterface::class);
        $emails->shouldReceive('mustVerify')->andReturnUsing(static fn (object $user): bool => $user instanceof UserModel && $user->id === $unverified->id);
        $this->app->instance(EmailVerificationPolicyInterface::class, $emails);

        $result = $this->search('zorbalina', $unverified, ['events', 'profiles'], 'events');

        $this->assertArrayNotHasKey('profiles', $result->counts);
        $this->assertSame(0, $result->total);
        $this->assertSame(['profiles' => 1], $this->search('zorbalina', UserModel::factory()->create(), ['events', 'profiles'], 'events')->counts);
    }

    public function test_profiles_nobody_else_may_find_have_no_document(): void
    {
        $hidden = $this->owner('Diana', ProfileVisibility::Hidden);
        $unnamed = $this->owner('Elena', ProfileVisibility::Public);
        UserModel::query()->whereKey($unnamed->id)->update(['display_name' => '   ']);
        $noBreak = $this->owner('Emma', ProfileVisibility::Public);
        UserModel::query()->whereKey($noBreak->id)->update(['display_name' => "\u{00A0}"]);
        $deactivated = $this->owner('Fátima', ProfileVisibility::Public);
        UserModel::query()->whereKey($deactivated->id)->update(['deleted_at' => now()]);
        $anonymized = $this->owner('Gema', ProfileVisibility::Public);
        UserModel::query()->whereKey($anonymized->id)->update(['anonymized_at' => now()]);
        $withoutRow = $this->owner('Helena', ProfileVisibility::Public);
        UserProfileModel::query()->whereKey($withoutRow->id)->delete();

        foreach ([$hidden, $unnamed, $noBreak, $deactivated, $anonymized, $withoutRow] as $owner) {
            $this->assertNull($this->source()->document($owner->id), (string) $owner->display_name);
        }
        $this->assertNull($this->source()->document((string) Str::uuid()));
        $this->assertNull($this->source()->document('not-a-uuid'));
    }

    public function test_documents_lists_only_the_profiles_that_may_be_found(): void
    {
        $public = $this->owner('Ana', ProfileVisibility::Public);
        $members = $this->owner('Berta', ProfileVisibility::Members);
        $this->owner('Carla', ProfileVisibility::Hidden);
        $deactivated = $this->owner('Diana', ProfileVisibility::Public);
        UserModel::query()->whereKey($deactivated->id)->update(['deleted_at' => now()]);

        $ids = [];
        foreach ($this->source()->documents() as $document) {
            $ids[] = $document->id;
        }

        sort($ids);
        $expected = [(string) $public->id, (string) $members->id];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    public function test_a_check_keeps_what_the_profile_page_would_show_to_the_person_searching(): void
    {
        $public = $this->owner('Ana', ProfileVisibility::Public);
        $members = $this->owner('Berta', ProfileVisibility::Members);
        $association = $this->owner('Carla', ProfileVisibility::Association);
        $partner = UserModel::factory()->create();
        $this->associationMembers([(string) $partner->id]);
        $ids = [$public->id, $members->id, $association->id];

        $this->assertSame([(string) $public->id], $this->source()->visibleSearchHits($ids, null));
        $this->assertSame([(string) $public->id, (string) $members->id], $this->sorted($this->source()->visibleSearchHits($ids, UserModel::factory()->create()), $ids));
        $this->assertSame([(string) $public->id, (string) $members->id, (string) $association->id], $this->sorted($this->source()->visibleSearchHits($ids, $partner), $ids));
    }

    public function test_a_check_drops_profiles_that_changed_before_their_document_was_refreshed(): void
    {
        $hidden = $this->owner('Ana', ProfileVisibility::Public);
        UserProfileModel::query()->whereKey($hidden->id)->update(['visibility' => ProfileVisibility::Hidden->value]);
        $deactivated = $this->owner('Berta', ProfileVisibility::Public);
        UserModel::query()->whereKey($deactivated->id)->update(['deleted_at' => now()]);
        $unnamed = $this->owner('Carla', ProfileVisibility::Public);
        UserModel::query()->whereKey($unnamed->id)->update(['display_name' => null]);
        $kept = $this->owner('Diana', ProfileVisibility::Public);

        $ids = [$hidden->id, $deactivated->id, $unnamed->id, $kept->id, (string) Str::uuid()];

        $this->assertSame([(string) $kept->id], $this->source()->visibleSearchHits($ids, null));
        // Not even for the owner: their own profile comes out as any other one
        $this->assertSame([], $this->source()->visibleSearchHits([$hidden->id], $hidden));
    }

    public function test_the_own_profile_comes_out_as_any_other(): void
    {
        $owner = $this->owner('Ana', ProfileVisibility::Members);

        $this->assertSame([(string) $owner->id], $this->source()->visibleSearchHits([$owner->id], $owner));
    }

    public function test_a_check_that_cannot_decide_about_the_person_searching_hides_what_needs_it(): void
    {
        $public = $this->owner('Ana', ProfileVisibility::Public);
        $association = $this->owner('Berta', ProfileVisibility::Association);
        $membership = Mockery::mock(AssociationMembershipServiceInterface::class);
        $membership->shouldReceive('isAssociationMember')->andThrow(new RuntimeException('roles unreadable'));
        $this->app->instance(AssociationMembershipServiceInterface::class, $membership);

        $visible = $this->source()->visibleSearchHits([$public->id, $association->id], UserModel::factory()->create());

        $this->assertSame([(string) $public->id], $visible);
    }

    public function test_a_check_of_ids_that_are_no_uuids_asks_nothing(): void
    {
        DB::enableQueryLog();
        $visible = $this->source()->visibleSearchHits(['not-a-uuid'], null);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $visible);
        $this->assertSame([], $queries);
    }

    public function test_a_check_costs_the_same_queries_whatever_the_number_of_profiles(): void
    {
        $viewer = UserModel::factory()->create();
        $few = [$this->owner('Ana', ProfileVisibility::Public)->id, $this->owner('Berta', ProfileVisibility::Members)->id];
        $many = [...$few];
        foreach (['Carla', 'Diana', 'Elena', 'Fátima'] as $name) {
            $many[] = $this->owner($name, ProfileVisibility::Members)->id;
        }
        // Settings read once per process are not part of what a check costs
        $this->queriesFor($few, $viewer);

        $this->assertSame($this->queriesFor($few, $viewer), $this->queriesFor($many, $viewer));
    }

    public function test_the_search_finds_a_profile_by_public_name_or_address_for_whoever_may_see_it(): void
    {
        $public = $this->owner('Ana Zorbalón', ProfileVisibility::Public);
        $this->owner('Berta Zorbalón', ProfileVisibility::Members);
        // Whoever searches has a profile too, found like any other: a surname made up by the factory could match
        $viewer = UserModel::factory()->create(['display_name' => 'Elena Mondragón']);

        $this->assertSame(['Ana Zorbalón'], $this->titles($this->search('zorbalón', null)));
        $this->assertSame(['Ana Zorbalón', 'Berta Zorbalón'], $this->titles($this->search('zorbalón', $viewer)));
        $this->assertSame(['Ana Zorbalón'], $this->titles($this->search($this->handleOf($public), null)));
    }

    public function test_a_profile_hidden_before_its_document_is_refreshed_is_not_found(): void
    {
        $this->owner('Ana Zorbalón', ProfileVisibility::Public);
        $hidden = $this->owner('Berta Zorbalón', ProfileVisibility::Public);
        // Hidden without its document being refreshed yet, as while the queued job waits
        UserProfileModel::query()->whereKey($hidden->id)->update(['visibility' => ProfileVisibility::Hidden->value]);

        $result = $this->search('zorbalón', null);

        $this->assertSame(['Ana Zorbalón'], $this->titles($result));
        $this->assertSame(['profiles' => 1], $result->counts);
    }

    public function test_reading_profiles_and_searching_queue_nothing(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $owner = $this->owner('Ana Zorbalón', ProfileVisibility::Public);
        $handle = $this->handleOf($owner);
        Queue::fake();

        $this->get('/miembros/'.$handle)->assertOk();
        $this->get('/buscar?q=zorbal%C3%B3n')->assertOk();
        $this->actingAs($admin);
        $this->get('/miembros/'.$handle)->assertOk();
        $this->get('/miembros/'.$handle.'/tarjeta')->assertOk();
        $this->get('/buscar?q=zorbal%C3%B3n')->assertOk();
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $owner, ImpersonationMode::Simulate);
        $this->get('/miembros/'.$handle)->assertOk();
        $this->get('/buscar?q=zorbal%C3%B3n')->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_a_new_public_name_refreshes_the_document(): void
    {
        $owner = $this->owner('Ana', ProfileVisibility::Public);

        $owner->update(['display_name' => 'Ana Zorbalón']);

        $this->assertSame('Ana Zorbalón', $this->stored($owner)?->title);
    }

    public function test_a_new_visibility_or_address_refreshes_the_document(): void
    {
        $owner = $this->owner('Ana', ProfileVisibility::Public);
        $profile = UserProfileModel::query()->findOrFail($owner->id);

        $profile->update(['visibility' => ProfileVisibility::Members]);
        $this->assertSame(SearchAudience::Authenticated->value, $this->stored($owner)?->audience);

        $profile->update(['handle' => 'ana-dragon']);
        $this->assertSame('/miembros/ana-dragon', $this->stored($owner)?->url);

        $profile->update(['visibility' => ProfileVisibility::Hidden]);
        $this->assertNull($this->stored($owner));
    }

    public function test_saving_what_is_not_in_the_document_queues_nothing(): void
    {
        $owner = $this->owner('Ana', ProfileVisibility::Public);
        $profile = UserProfileModel::query()->findOrFail($owner->id);
        Queue::fake();

        $profile->update(['bio' => 'Juego a rol los viernes', 'show_membership' => true]);
        // The media library follows the avatar on its own; the search document has none
        $owner->update(['avatar_public_id' => 'avatars/ana']);

        Queue::assertNotPushed(RefreshSearchDocumentJob::class);
    }

    public function test_deactivating_and_restoring_an_account_follow_its_document(): void
    {
        $owner = $this->owner('Ana', ProfileVisibility::Public);

        $owner->delete();
        $this->assertNull($this->stored($owner));

        $owner->restore();
        $this->assertSame('Ana', $this->stored($owner)?->title);
    }

    public function test_anonymizing_an_account_removes_its_document(): void
    {
        $owner = $this->owner('Ana', ProfileVisibility::Public);
        $this->assertNotNull($this->stored($owner));

        $this->app->make(UserServiceInterface::class)->anonymize((string) $owner->id);

        $this->assertNull($this->stored($owner));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function owner(string $name, ProfileVisibility $visibility, array $attributes = []): UserModel
    {
        $owner = UserModel::factory()->create(['display_name' => $name, ...$attributes]);
        UserProfileModel::query()->findOrFail($owner->id)->update(['visibility' => $visibility]);

        return $owner->refresh();
    }

    private function handleOf(UserModel $owner): string
    {
        return UserProfileModel::query()->findOrFail($owner->id)->handle;
    }

    private function source(): ProfileSearchSource
    {
        return $this->app->make(ProfileSearchSource::class);
    }

    /**
     * Read again on every call: the document changes between them.
     *
     * @phpstan-impure
     */
    private function stored(UserModel $owner): ?SearchDocumentModel
    {
        return SearchDocumentModel::query()->where('type', 'profiles')->where('source_id', (string) $owner->id)->first();
    }

    /**
     * @param  list<string>  $members
     */
    private function associationMembers(array $members): void
    {
        $membership = Mockery::mock(AssociationMembershipServiceInterface::class);
        $membership->shouldReceive('isAssociationMember')->andReturnUsing(
            static fn (object $user): bool => $user instanceof UserModel && in_array((string) $user->id, $members, true),
        );
        $membership->shouldReceive('roleName')->andReturn('socio');
        $this->app->instance(AssociationMembershipServiceInterface::class, $membership);
    }

    /**
     * The visible ids in the order they were asked for.
     *
     * @param  list<string>  $visible
     * @param  list<string>  $asked
     * @return list<string>
     */
    private function sorted(array $visible, array $asked): array
    {
        return array_values(array_filter(array_map(strval(...), $asked), static fn (string $id): bool => in_array($id, $visible, true)));
    }

    /**
     * @param  non-empty-list<string>  $ids
     */
    private function queriesFor(array $ids, UserModel $viewer): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->source()->visibleSearchHits($ids, $viewer);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * As the search page runs it: the audiences come from the resolver, as for any search.
     *
     * @param  list<string>  $types
     */
    private function search(string $query, ?UserModel $user, array $types = ['profiles'], ?string $type = null): SiteSearchResultDTO
    {
        return $this->app->make(DatabaseSiteSearch::class)->search(new SiteSearchQueryDTO(
            query: $query,
            audiences: $this->app->make(SearchAudienceResolverInterface::class)->for($user),
            types: $types,
            type: $type,
            offset: 0,
            limit: 20,
            user: $user,
            includeHelp: false,
        ));
    }

    /**
     * @return list<string>
     */
    private function titles(SiteSearchResultDTO $result): array
    {
        $titles = array_map(static fn ($hit): string => $hit->title, $result->hits);
        sort($titles);

        return $titles;
    }
}
