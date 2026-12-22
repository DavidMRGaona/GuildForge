<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Preferences;

use App\Application\Mail\Contracts\MailDeliveryRuleInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailDigestLineDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailPauseServiceInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Mail\Services\MailUnsubscribeLinksInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\Mail\Enums\MailPauseDuration;
use App\Domain\Mail\Repositories\MailPreferenceRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Mail\Preferences\MailCategoryRegistry;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Mail\CategorizedTestNotification;
use Tests\Support\Mail\DigestLineTestNotification;
use Tests\Support\Mail\SubjectTestNotification;
use Tests\Support\SiteNotifications\SiteTestNotification;
use Tests\TestCase;

/**
 * An optional category whose mail is off by default (core#1071): the bell tells everybody, the
 * mail only goes to whoever turned it on. It fails closed, unlike every other category.
 */
final class MailOffByDefaultTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string QUIET = 'example.documents';

    private const string QUIET_SWITCH = 'example.minor';

    private const string USUAL = 'example.reminders';

    /**
     * @var list<string>
     */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $registry = new MailCategoryRegistry(rejectsInvalidCategories: true);
        $this->app->instance(MailCategoryRegistryInterface::class, $registry);
        $registry->registerMany([
            MailCategoryDTO::optional(
                key: self::QUIET,
                section: 'Example section',
                label: 'Documents',
                description: 'When a document is published',
                digestible: true,
                site: true,
                mailOffByDefault: true,
            ),
            MailCategoryDTO::optional(
                key: self::QUIET_SWITCH,
                section: 'Example section',
                label: 'Minor',
                description: 'Without a daily digest',
                mailOffByDefault: true,
            ),
            MailCategoryDTO::optional(
                key: self::USUAL,
                section: 'Example section',
                label: 'Reminders',
                description: 'Before it starts',
            ),
        ], 'example');

        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            $this->sent[] = $event->channel;
        });
    }

    public function test_without_a_choice_the_notice_reaches_the_bell_and_not_the_mail(): void
    {
        $user = UserModel::factory()->create();

        $this->notifyByBoth($user);

        $this->assertSame([HasSiteNotification::CHANNEL], $this->sent);
        $this->assertDatabaseHas('site_notifications', ['user_id' => $user->id, 'category' => self::QUIET]);
    }

    public function test_once_turned_on_the_mail_is_sent_too(): void
    {
        $user = UserModel::factory()->create();
        $this->choose($user, MailDelivery::Immediate);

        $this->notifyByBoth($user);

        $this->assertSame([HasSiteNotification::CHANNEL, 'mail'], $this->sent);
    }

    public function test_a_digest_choice_keeps_the_notice_for_the_digest(): void
    {
        $user = UserModel::factory()->create();
        $this->choose($user, MailDelivery::Digest);

        $user->notify(new DigestLineTestNotification(self::QUIET, new MailDigestLineDTO('Acta publicada')));

        $this->assertSame([], $this->sent);
        $this->assertSame('Acta publicada', DB::table('user_mail_digest_items')->sole()->line);
    }

    public function test_without_a_choice_nothing_is_kept_for_the_digest(): void
    {
        UserModel::factory()->create()->notify(new DigestLineTestNotification(self::QUIET, new MailDigestLineDTO('Acta publicada')));

        $this->assertSame([], $this->sent);
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_turned_off_again_the_mail_is_not_sent(): void
    {
        $user = UserModel::factory()->create();
        $this->choose($user, MailDelivery::Immediate);
        $this->choose($user, MailDelivery::None);

        $user->notify(new CategorizedTestNotification(self::QUIET));

        $this->assertSame([], $this->sent);
    }

    public function test_a_pause_holds_back_the_mail_that_was_turned_on(): void
    {
        $user = UserModel::factory()->create();
        $this->choose($user, MailDelivery::Immediate);
        $this->app->make(MailPauseServiceInterface::class)->pause($user, MailPauseDuration::Indefinite);

        $this->notifyByBoth($user);

        $this->assertSame([HasSiteNotification::CHANNEL], $this->sent);
    }

    public function test_muting_a_thing_holds_back_the_mail_that_was_turned_on(): void
    {
        $user = UserModel::factory()->create();
        $this->choose($user, MailDelivery::Immediate);
        $muted = new MailSubjectDTO('example.document', 'd-1', 'Acta');
        $this->app->make(MailSubjectMuteServiceInterface::class)->mute($user, $muted);

        $user->notify(new SubjectTestNotification(self::QUIET, $muted));
        $this->assertSame([], $this->sent);

        $user->notify(new SubjectTestNotification(self::QUIET, new MailSubjectDTO('example.document', 'd-2', 'Cuentas')));
        $this->assertSame(['mail'], $this->sent);
    }

    public function test_a_digest_choice_is_sent_at_once_when_the_digest_is_no_longer_offered(): void
    {
        $user = UserModel::factory()->create();
        // As left by a module that stopped marking the category as digestible
        $this->app->make(MailPreferenceRepositoryInterface::class)
            ->save(UserId::fromString($user->id), [self::QUIET_SWITCH => MailDelivery::Digest]);

        $user->notify(new CategorizedTestNotification(self::QUIET_SWITCH));

        $this->assertSame(['mail'], $this->sent);
        $this->assertSame('immediate', $this->deliveryShown($user, self::QUIET_SWITCH));
        $this->assertSame(0, DB::table('user_mail_digest_items')->count());
    }

    public function test_the_choice_of_one_person_says_nothing_about_another(): void
    {
        $this->choose(UserModel::factory()->create(), MailDelivery::Immediate);

        UserModel::factory()->create()->notify(new CategorizedTestNotification(self::QUIET));

        $this->assertSame([], $this->sent);
    }

    public function test_the_profile_shows_it_off_with_the_digest_on_offer(): void
    {
        $this->actingAs(UserModel::factory()->create())->get('/perfil?tab=mail')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('mailPreferences.sections.0.categories.0.key', self::QUIET)
                ->where('mailPreferences.sections.0.categories.0.enabled', false)
                ->where('mailPreferences.sections.0.categories.0.delivery', 'none')
                ->where('mailPreferences.sections.0.categories.0.digestible', true)
                ->where('mailPreferences.sections.0.categories.0.mail', true)
                ->where('mailPreferences.sections.0.categories.0.siteEnabled', true)
                ->where('mailPreferences.sections.0.categories.1.delivery', 'none')
                ->where('mailPreferences.sections.0.categories.2.key', self::USUAL)
                ->where('mailPreferences.sections.0.categories.2.delivery', 'immediate'));
    }

    /**
     * @return iterable<string, array{string, bool|string, string}>
     */
    public static function turnedOn(): iterable
    {
        yield 'at once, among three choices' => [self::QUIET, 'immediate', 'immediate'];
        yield 'the daily digest' => [self::QUIET, 'digest', 'digest'];
        yield 'the switch' => [self::QUIET_SWITCH, true, 'immediate'];
    }

    #[DataProvider('turnedOn')]
    public function test_turning_it_on_in_the_profile_is_stored_and_shown(string $key, bool|string $choice, string $delivery): void
    {
        $user = UserModel::factory()->create();

        $this->actingAs($user)->put('/perfil/correos', ['preferences' => [$key => $choice]])->assertSessionHas('success');

        $row = DB::table('user_mail_preferences')->where('user_id', $user->id)->where('category', $key)->sole();
        $this->assertSame([1, $delivery === 'digest' ? 1 : 0], [(int) $row->enabled, (int) $row->digest]);
        $this->assertSame($delivery, $this->deliveryShown($user, $key));
        $this->assertTrue($this->receives($user, $key));
    }

    public function test_the_unsubscribe_link_of_a_mail_turns_it_off_and_undoes_it(): void
    {
        $user = UserModel::factory()->create();
        $this->choose($user, MailDelivery::Immediate);
        $link = $this->app->make(MailUnsubscribeLinksInterface::class)->unsubscribeUrl($user->id, self::QUIET);

        $this->post($link);
        $this->assertFalse($this->receives($user, self::QUIET));

        $this->delete($link);
        $this->assertTrue($this->receives($user, self::QUIET));
    }

    public function test_preferences_that_cannot_be_read_hold_the_mail_back(): void
    {
        $user = UserModel::factory()->create();
        $this->choose($user, MailDelivery::Immediate);
        $log = Log::spy();
        $repository = Mockery::mock(MailPreferenceRepositoryInterface::class);
        $repository->shouldReceive('choicesFor')->andThrow(new RuntimeException('Database down'));
        $this->app->instance(MailPreferenceRepositoryInterface::class, $repository);

        $user->notify(new CategorizedTestNotification(self::QUIET));
        $this->assertSame([], $this->sent);
        $log->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'not sent') && $context['category'] === self::QUIET)
            ->once();

        // Every other category keeps going out: missing a cancellation is worse
        $user->notify(new CategorizedTestNotification(self::USUAL));
        $this->assertSame(['mail'], $this->sent);
    }

    public function test_any_delivery_rule_that_fails_holds_the_mail_back(): void
    {
        $user = UserModel::factory()->create();
        $this->choose($user, MailDelivery::Immediate);
        $rule = new class implements MailDeliveryRuleInterface
        {
            public function allows(object $user, MailCategoryDTO $category, ?MailSubjectDTO $subject = null): bool
            {
                throw new RuntimeException('Unavailable');
            }
        };
        $this->app->instance('test.mail-rule', $rule);
        $this->app->tag(['test.mail-rule'], MailDeliveryRuleInterface::TAG);

        $this->assertFalse($this->receives($user, self::QUIET));
        $this->assertTrue($this->receives($user, self::USUAL));
    }

    public function test_a_check_that_fails_as_a_whole_holds_the_mail_back(): void
    {
        $user = UserModel::factory()->create();
        $service = Mockery::mock(MailPreferenceServiceInterface::class);
        $service->shouldReceive('receives')->andThrow(new RuntimeException('Unavailable'));
        $this->app->instance(MailPreferenceServiceInterface::class, $service);

        $user->notify(new CategorizedTestNotification(self::QUIET));
        $this->assertSame([], $this->sent);

        $user->notify(new CategorizedTestNotification(self::USUAL));
        $this->assertSame(['mail'], $this->sent);
    }

    private function notifyByBoth(UserModel $user): void
    {
        $user->notify(new SiteTestNotification(
            self::QUIET,
            new SiteNotificationDTO(title: 'Acta publicada', url: '/transparencia'),
            channels: [HasSiteNotification::CHANNEL, 'mail'],
        ));
    }

    private function choose(UserModel $user, MailDelivery $delivery): void
    {
        $this->app->make(MailPreferenceServiceInterface::class)->update($user, [self::QUIET => $delivery]);
    }

    private function receives(UserModel $user, string $key): bool
    {
        $category = $this->app->make(MailCategoryRegistryInterface::class)->find($key);
        $this->assertNotNull($category);

        return $this->app->make(MailPreferenceServiceInterface::class)->receives($user, $category);
    }

    private function deliveryShown(UserModel $user, string $key): ?string
    {
        foreach ($this->app->make(MailPreferenceServiceInterface::class)->sectionsFor($user) as $section) {
            foreach ($section->categories as $category) {
                if ($category->key === $key) {
                    return $category->delivery;
                }
            }
        }

        return null;
    }
}
