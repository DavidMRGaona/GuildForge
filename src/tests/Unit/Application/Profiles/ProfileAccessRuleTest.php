<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Profiles;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\Profiles\DTOs\PublicProfileDTO;
use App\Application\Profiles\Services\ProfileAccessRule;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Domain\Profiles\Exceptions\ProfileAccessUnavailableException;
use App\Domain\Profiles\ProfileVisibility;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * Who sees a public profile: every visibility × every kind of viewer × every state of the owner.
 */
final class ProfileAccessRuleTest extends TestCase
{
    private const string OWNER = 'owner-id';

    /** Viewers whose account must still verify its email. */
    private const array UNVERIFIED = ['unverified-member', 'unverified-socio'];

    /** Viewers who are association members. */
    private const array SOCIOS = ['socio', 'unverified-socio'];

    /**
     * What an active owner with a public name allows, per visibility and viewer.
     *
     * @var array<string, array<string, bool>>
     */
    private const array ACTIVE_OWNER_WITH_NAME = [
        'public' => ['guest' => true, 'owner' => true, 'member' => true, 'unverified-member' => true, 'socio' => true, 'unverified-socio' => true],
        'members' => ['guest' => false, 'owner' => true, 'member' => true, 'unverified-member' => false, 'socio' => true, 'unverified-socio' => false],
        'association' => ['guest' => false, 'owner' => true, 'member' => false, 'unverified-member' => false, 'socio' => true, 'unverified-socio' => false],
        'hidden' => ['guest' => false, 'owner' => true, 'member' => false, 'unverified-member' => false, 'socio' => false, 'unverified-socio' => false],
    ];

    /** @var list<string> */
    private array $logged = [];

    /** @var list<string> */
    private array $checks = [];

    /**
     * @return iterable<string, array{ProfileVisibility, string, string, bool}>
     */
    public static function matrix(): iterable
    {
        foreach (ProfileVisibility::cases() as $visibility) {
            foreach (self::ACTIVE_OWNER_WITH_NAME[$visibility->value] as $viewer => $expected) {
                yield "{$visibility->value} · {$viewer} · active" => [$visibility, $viewer, 'active', $expected];
                // Without a public name only the owner sees it, with a prompt to choose one
                yield "{$visibility->value} · {$viewer} · without public name" => [$visibility, $viewer, 'nameless', $viewer === 'owner'];
                // A deactivated or anonymized account is seen by nobody, its owner included
                yield "{$visibility->value} · {$viewer} · deactivated" => [$visibility, $viewer, 'deactivated', false];
                yield "{$visibility->value} · {$viewer} · anonymized" => [$visibility, $viewer, 'anonymized', false];
            }
        }
    }

    #[DataProvider('matrix')]
    public function test_who_sees_the_profile(ProfileVisibility $visibility, string $viewer, string $ownerState, bool $expected): void
    {
        $rule = $this->rule();

        $this->assertSame($expected, $rule->canView($this->profile($visibility, $ownerState), $this->viewer($viewer)));
        $this->assertSame([], $this->logged);
    }

    public function test_a_blank_public_name_counts_as_none(): void
    {
        $profile = $this->profile(ProfileVisibility::Public, 'active', publicName: "   \t");

        $this->assertFalse($this->rule()->canView($profile, null));
        $this->assertTrue($this->rule()->canView($profile, $this->viewer('owner')));
    }

    public function test_the_owner_is_recognised_by_the_account_id(): void
    {
        $rule = $this->rule();
        $profile = $this->profile(ProfileVisibility::Hidden, 'active');

        $this->assertTrue($rule->isOwner($profile, $this->viewer('owner')));
        $this->assertFalse($rule->isOwner($profile, $this->viewer('member')));
        $this->assertFalse($rule->isOwner($profile, null));
    }

    public function test_a_failing_email_check_hides_the_profile_and_is_logged(): void
    {
        $rule = $this->rule(emailsFail: true);

        $this->assertFalse($rule->canView($this->profile(ProfileVisibility::Members, 'active'), $this->viewer('member')));
        $this->assertSame(['warning'], $this->logged);
    }

    public function test_a_failing_membership_check_hides_the_profile_and_is_logged(): void
    {
        $rule = $this->rule(membershipFails: true);

        $this->assertFalse($rule->canView($this->profile(ProfileVisibility::Association, 'active'), $this->viewer('socio')));
        $this->assertSame(['warning'], $this->logged);
    }

    public function test_the_owner_needs_no_check_that_could_fail(): void
    {
        $rule = $this->rule(emailsFail: true, membershipFails: true);

        $this->assertTrue($rule->canView($this->profile(ProfileVisibility::Association, 'active'), $this->viewer('owner')));
        $this->assertSame([], $this->logged);
    }

    /**
     * A page of authors (core#776) is decided exactly as each profile would be on its own, for every
     * kind of viewer.
     */
    public function test_a_page_of_profiles_is_decided_as_each_one_would_be(): void
    {
        $profiles = [];
        foreach (ProfileVisibility::cases() as $visibility) {
            foreach (['active', 'nameless', 'deactivated', 'anonymized'] as $state) {
                $profiles[] = $this->profile($visibility, $state, userId: $visibility->value.'-'.$state);
            }
        }
        $profiles[] = $this->profile(ProfileVisibility::Hidden, 'active');

        foreach (array_keys(self::ACTIVE_OWNER_WITH_NAME['public']) as $kind) {
            $viewer = $this->viewer($kind);
            $expected = array_values(array_map(
                static fn (PublicProfileDTO $profile): string => $profile->userId,
                array_filter($profiles, fn (PublicProfileDTO $profile): bool => $this->rule()->canView($profile, $viewer)),
            ));

            $this->assertSame($expected, $this->rule()->visibleAmong($profiles, $viewer), $kind);
        }

        $this->assertSame([], $this->logged);
    }

    public function test_a_page_asks_about_the_viewer_once_whatever_the_number_of_profiles(): void
    {
        $profiles = [];
        foreach (range(1, 5) as $n) {
            $profiles[] = $this->profile(ProfileVisibility::Members, 'active', userId: 'members-'.$n);
            $profiles[] = $this->profile(ProfileVisibility::Association, 'active', userId: 'association-'.$n);
        }

        $this->checks = [];
        $this->assertCount(10, $this->rule()->visibleAmong($profiles, $this->viewer('socio')));

        $this->assertSame(['email', 'membership'], $this->checks);
    }

    public function test_a_failing_check_hides_only_the_profiles_that_need_it_and_is_logged_once(): void
    {
        $profiles = [
            $this->profile(ProfileVisibility::Public, 'active', userId: 'public'),
            $this->profile(ProfileVisibility::Association, 'active', userId: 'association-1'),
            $this->profile(ProfileVisibility::Association, 'active', userId: 'association-2'),
            $this->profile(ProfileVisibility::Members, 'active', userId: 'members'),
        ];

        $this->assertSame(['public', 'members'], $this->rule(membershipFails: true)->visibleAmong($profiles, $this->viewer('socio')));
        $this->assertSame(['warning'], $this->logged);
    }

    public function test_the_strict_page_is_decided_as_the_lenient_one_while_every_check_answers(): void
    {
        $profiles = [];
        foreach (ProfileVisibility::cases() as $visibility) {
            foreach (['active', 'nameless', 'deactivated', 'anonymized'] as $state) {
                $profiles[] = $this->profile($visibility, $state, userId: $visibility->value.'-'.$state);
            }
        }

        foreach (array_keys(self::ACTIVE_OWNER_WITH_NAME['public']) as $kind) {
            $viewer = $this->viewer($kind);

            $this->assertSame($this->rule()->visibleAmong($profiles, $viewer), $this->rule()->visibleAmongOrFail($profiles, $viewer), $kind);
        }

        $this->assertSame([], $this->logged);
    }

    /**
     * @return iterable<string, array{bool, bool, ProfileVisibility}>
     */
    public static function failingChecks(): iterable
    {
        yield 'email, members profile' => [true, false, ProfileVisibility::Members];
        yield 'email, association profile' => [true, false, ProfileVisibility::Association];
        yield 'membership, association profile' => [false, true, ProfileVisibility::Association];
    }

    #[DataProvider('failingChecks')]
    public function test_the_strict_page_throws_when_a_check_it_needs_fails(bool $emailsFail, bool $membershipFails, ProfileVisibility $visibility): void
    {
        $profiles = [
            $this->profile(ProfileVisibility::Public, 'active', userId: 'public'),
            $this->profile($visibility, 'active', userId: 'needs-the-check'),
        ];

        try {
            $this->rule($emailsFail, $membershipFails)->visibleAmongOrFail($profiles, $this->viewer('socio'));
            $this->fail('A page the rule could not decide must not be answered.');
        } catch (ProfileAccessUnavailableException $exception) {
            // Neither the cause nor anything it says reaches whoever catches it
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('unreadable', $exception->getMessage());
        }

        // Logged once, as the lenient page logs it
        $this->assertSame(['warning'], $this->logged);
        // The lenient page still answers the profiles it could decide
        $this->assertSame(['public'], $this->rule($emailsFail, $membershipFails)->visibleAmong($profiles, $this->viewer('socio')));
    }

    public function test_the_strict_page_never_throws_for_a_check_it_does_not_need(): void
    {
        $public = $this->profile(ProfileVisibility::Public, 'active', userId: 'public');
        $members = $this->profile(ProfileVisibility::Members, 'active', userId: 'members');
        $hidden = $this->profile(ProfileVisibility::Hidden, 'active', userId: 'hidden');
        $own = $this->profile(ProfileVisibility::Association, 'active');
        $deactivated = $this->profile(ProfileVisibility::Members, 'deactivated', userId: 'deactivated');

        // A failing membership check is never asked for public, members or hidden profiles
        $this->assertSame(['public', 'members'], $this->rule(membershipFails: true)->visibleAmongOrFail([$public, $members, $hidden], $this->viewer('socio')));
        // Signed in, but only public profiles: the failing email check is never needed
        $this->assertSame(['public'], $this->rule(emailsFail: true, membershipFails: true)->visibleAmongOrFail([$public], $this->viewer('member')));
        // A guest is never asked about: it is not signed in
        $this->assertSame(['public'], $this->rule(emailsFail: true, membershipFails: true)->visibleAmongOrFail([$public, $members, $own], null));
        // The owner, deactivated or anonymized accounts and nameless profiles need no check
        $this->assertSame([self::OWNER], $this->rule(emailsFail: true, membershipFails: true)->visibleAmongOrFail([$own, $deactivated], $this->viewer('owner')));
        $this->assertSame([], $this->logged);
    }

    public function recordLog(string $level): void
    {
        $this->logged[] = $level;
    }

    public function recordCheck(string $check): void
    {
        $this->checks[] = $check;
    }

    private function rule(bool $emailsFail = false, bool $membershipFails = false): ProfileAccessRule
    {
        $emails = new readonly class($emailsFail, self::UNVERIFIED, $this) implements EmailVerificationPolicyInterface
        {
            /** @param list<string> $unverified */
            public function __construct(private bool $fail, private array $unverified, private ProfileAccessRuleTest $test) {}

            public function mustVerify(object $user): bool
            {
                $this->test->recordCheck('email');

                if ($this->fail) {
                    throw new RuntimeException('settings unreadable');
                }

                return $user instanceof Authenticatable && in_array($user->getAuthIdentifier(), $this->unverified, true);
            }
        };

        $membership = new readonly class($membershipFails, self::SOCIOS, $this) implements AssociationMembershipServiceInterface
        {
            /** @param list<string> $socios */
            public function __construct(private bool $fail, private array $socios, private ProfileAccessRuleTest $test) {}

            public function roleName(): string
            {
                return 'socio';
            }

            public function isAssociationMember(object $user): bool
            {
                $this->test->recordCheck('membership');

                if ($this->fail) {
                    throw new RuntimeException('roles unreadable');
                }

                return $user instanceof Authenticatable && in_array($user->getAuthIdentifier(), $this->socios, true);
            }
        };

        $test = $this;
        $log = new class($test) extends AbstractLogger
        {
            public function __construct(private readonly ProfileAccessRuleTest $test) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->test->recordLog((string) $level);
            }
        };

        return new ProfileAccessRule($emails, $membership, $log);
    }

    private function profile(ProfileVisibility $visibility, string $state, ?string $publicName = 'Ana Prueba', string $userId = self::OWNER): PublicProfileDTO
    {
        return new PublicProfileDTO(
            userId: $userId,
            handle: 'ana-prueba',
            publicName: $state === 'nameless' ? null : $publicName,
            visibility: $visibility,
            deactivated: $state === 'deactivated',
            anonymized: $state === 'anonymized',
        );
    }

    private function viewer(string $kind): ?Authenticatable
    {
        return match ($kind) {
            'guest' => null,
            'owner' => new GenericUser(['id' => self::OWNER]),
            default => new GenericUser(['id' => $kind]),
        };
    }
}
