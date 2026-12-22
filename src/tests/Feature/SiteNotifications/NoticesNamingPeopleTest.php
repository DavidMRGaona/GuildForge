<?php

declare(strict_types=1);

namespace Tests\Feature\SiteNotifications;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailDigestLineDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\DTOs\SiteNotificationGroupDTO;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Application\WebPush\Services\WebPushNotifierInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Repositories\EloquentSiteNotificationRepository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\Mail\DigestLineTestNotification;
use Tests\Support\SiteNotifications\AssertsNamedPeople;
use Tests\Support\SiteNotifications\SiteTestNotification;
use Tests\TestCase;

/**
 * The notices and digest lines other people hold must not keep the name of somebody whose data is
 * erased, be it the actor, somebody else the text names or a guest without an account (core#1152).
 */
final class NoticesNamingPeopleTest extends TestCase
{
    use AssertsNamedPeople;
    use LazilyRefreshDatabase;

    private UserModel $owner;

    private UserModel $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.replies', section: 'Example', label: 'Replies', description: 'D', digestible: true, site: true),
            'example',
        );
        $this->owner = UserModel::factory()->create();
        $this->ana = UserModel::factory()->create();
    }

    public function test_erasing_an_account_takes_the_notices_that_name_it_without_being_the_actor(): void
    {
        $rival = UserModel::factory()->create();
        $this->notice('/gana-ana', [PersonReference::account((string) $this->ana->id)], actorId: (string) $rival->id);
        $this->notice('/sin-ana', [], actorId: (string) $rival->id);

        $this->erase($this->ana);

        $this->assertSame(['/sin-ana'], $this->urls());
        $this->assertSame(1, $this->app->make(SiteNotificationServiceInterface::class)->unreadCount($this->owner));
        // Only the reference of the actor left
        $this->assertSame(['core.account:'.$rival->id], DB::table('site_notification_people')->pluck('reference')->all());
    }

    public function test_a_module_forgets_the_guests_it_erases_read_or_not_and_private_ones_too(): void
    {
        [$guest, $other] = [$this->participant(), $this->participant()];
        $this->notice('/leido', [$guest]);
        SiteNotificationModel::query()->update(['read_at' => now()]);
        $this->notice('/privado', [$guest], private: true);
        $this->notice('/otra-persona', [$other]);
        $this->notice('/dos-personas', [$other, $guest]);

        $this->people()->forget([$guest]);
        $this->people()->forget([$guest]);

        $this->assertSame(['/otra-persona'], $this->urls());
        $this->assertSame([$other->value()], DB::table('site_notification_people')->pluck('reference')->all());
    }

    public function test_a_group_adds_up_the_people_of_each_notice_and_goes_whole(): void
    {
        $guests = [$this->participant(), $this->participant(), $this->participant()];
        foreach ($guests as $guest) {
            $this->notice('/torneo', [$guest], groupKey: 'tournament:1');
        }
        $this->notice('/torneo', [$guests[2]], groupKey: 'tournament:1');
        $this->assertSame(4, (int) SiteNotificationModel::query()->sole()->count);
        $this->assertSame(3, DB::table('site_notification_people')->count());

        $this->people()->forget([$guests[0]]);

        $this->assertSame([], $this->urls());
        $this->assertSame(0, DB::table('site_notification_people')->count());
    }

    public function test_an_actor_trimmed_off_a_very_big_group_is_still_found(): void
    {
        $this->notice('/tema', [], actorId: (string) $this->ana->id, groupKey: 'topic:1');
        for ($i = 0; $i < EloquentSiteNotificationRepository::MAX_ACTORS; $i++) {
            $this->notice('/tema', [], actorId: (string) Str::uuid(), groupKey: 'topic:1');
        }
        $this->assertNotContains((string) $this->ana->id, SiteNotificationModel::query()->sole()->actor_ids ?? []);

        $this->app->make(SiteNotificationServiceInterface::class)->forgetActor((string) $this->ana->id);

        $this->assertSame([], $this->urls());
    }

    public function test_the_lines_waiting_for_the_digest_go_too(): void
    {
        $this->chooseDigest();
        $guest = $this->participant();
        $this->line('Ana gana', [PersonReference::account((string) $this->ana->id)]);
        $this->line('Un invitado se apunta', [$guest]);
        $this->line('Hay una mesa nueva', []);

        $this->erase($this->ana);
        $this->assertEqualsCanonicalizing(['Un invitado se apunta', 'Hay una mesa nueva'], $this->lines());

        $this->people()->forget([$guest]);
        $this->assertSame(['Hay una mesa nueva'], $this->lines());
        $this->assertSame(0, DB::table('user_mail_digest_item_people')->count());
    }

    public function test_a_preview_leaves_everything_as_it_was(): void
    {
        $this->chooseDigest();
        $this->notice('/gana-ana', [PersonReference::account((string) $this->ana->id)]);
        $this->line('Ana gana', [PersonReference::account((string) $this->ana->id)]);

        $result = $this->app->make(PersonalDataReaderInterface::class)->previewErasure(PersonalDataSubject::forAccount((string) $this->ana->id));

        $this->assertTrue($result->isRead());
        $this->assertSame(['/gana-ana'], $this->urls());
        $this->assertSame(['Ana gana'], $this->lines());
        $this->assertSame(1, DB::table('site_notification_people')->count());
        $this->assertSame(1, DB::table('user_mail_digest_item_people')->count());
    }

    public function test_it_belongs_to_the_transaction_of_whoever_calls(): void
    {
        $guest = $this->participant();
        $this->notice('/torneo', [$guest]);

        try {
            DB::transaction(function () use ($guest): void {
                $this->people()->forget([$guest]);
                throw new RuntimeException('Something else failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(['/torneo'], $this->urls());
    }

    public function test_pruning_and_deleting_the_recipient_leave_no_references(): void
    {
        $this->chooseDigest();
        $this->notice('/viejo', [$this->participant()]);
        SiteNotificationModel::query()->update(['notified_at' => now()->subDays(200)]);
        $this->app->make(SiteNotificationServiceInterface::class)->prune(90, 180);
        $this->assertSame(0, DB::table('site_notification_people')->count());

        $this->notice('/nuevo', [$this->participant()]);
        $this->line('Una línea', [$this->participant()]);
        $this->owner->forceDelete();
        $this->assertSame(0, DB::table('site_notification_people')->count());
        $this->assertSame(0, DB::table('user_mail_digest_item_people')->count());
    }

    public function test_an_invalid_reference_costs_neither_the_notice_nor_the_line_and_is_never_logged(): void
    {
        $log = Log::spy();
        $this->chooseDigest();
        $guest = $this->participant();
        /** @var list<PersonReference> $people One of them a mistake no type stops at run time */
        $people = Arr::wrap([PersonReference::of('tournaments.participant', 'ana@example.test'), 'ana@example.test', $guest]);

        $this->notice('/torneo', $people);
        $this->line('Ana se apunta', $people);

        $this->assertSame(['/torneo'], $this->urls());
        $this->assertSame(['Ana se apunta'], $this->lines());
        $this->assertSame([$guest->value()], DB::table('site_notification_people')->pluck('reference')->all());
        $this->assertSame([$guest->value()], DB::table('user_mail_digest_item_people')->pluck('reference')->all());
        $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            $this->assertStringNotContainsString('example.test', $message.json_encode($context));

            return ($context['reason'] ?? null) === 'id' && $context['notification'] === SiteTestNotification::class;
        })->once();
    }

    public function test_a_guest_who_wins_costs_neither_the_notice_nor_a_warning(): void
    {
        $log = Log::spy();
        $this->chooseDigest();
        $guest = $this->participant();

        // As a module writes it: the record's account, null for a guest, and the record
        $this->notice('/gana-un-invitado', [PersonReference::account(null), $guest]);
        $this->line('Gana un invitado', [PersonReference::account(null), $guest]);

        $this->assertSame(['/gana-un-invitado'], $this->urls());
        $this->assertSame(['Gana un invitado'], $this->lines());
        $this->assertSame([$guest->value()], DB::table('site_notification_people')->pluck('reference')->all());
        $log->shouldNotHaveReceived('warning');

        $this->people()->forget([PersonReference::account(null)]);
        $this->assertSame(['/gana-un-invitado'], $this->urls());
        $this->people()->forget([PersonReference::account(null), $guest]);
        $this->assertSame([], $this->urls());
        $this->assertSame([], $this->lines());
    }

    public function test_a_bot_is_named_and_forgotten_as_an_account(): void
    {
        DB::table('users')->where('id', $this->ana->id)->update(['bot_key' => 'forum.publisher']);
        $bot = PersonReference::account((string) $this->ana->id);

        $this->notice('/la-nombra', [$bot]);
        $this->notice('/es-el-actor', [], actorId: $bot->accountId());
        $this->assertSame(['/es-el-actor', '/la-nombra'], $this->urls());

        $this->people()->forget([$bot]);
        $this->assertSame([], $this->urls());

        // The scope that hides bots does not hide one that was anonymized
        DB::table('users')->where('id', $this->ana->id)->update(['anonymized_at' => now()]);
        $this->notice('/la-nombra', [$bot]);
        $this->assertSame([], $this->urls());
    }

    public function test_the_check_for_modules_finds_what_an_account_only_caused(): void
    {
        $this->chooseDigest();
        $ana = PersonReference::account((string) $this->ana->id);
        $this->notice('/es-el-actor', [], actorId: (string) $this->ana->id);
        // As stored before the references existed
        DB::table('site_notification_people')->delete();
        $this->owner->notify(new DigestLineTestNotification('example.replies', new MailDigestLineDTO('Ana se ha apuntado', null, (string) $this->ana->id)));

        $this->assertSame([1, 1], $this->noticesNaming($ana));
        $this->people()->forget([$ana]);
        $this->assertNoNoticeNames($ana);
    }

    public function test_forgetting_an_invalid_reference_fails_before_anything_goes(): void
    {
        $guest = $this->participant();
        $this->notice('/torneo', [$guest]);

        try {
            $this->people()->forget([$guest, PersonReference::of('tournaments.participant', 'ana@example.test')]);
            $this->fail('An erasure that cannot forget somebody must not look done.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString('example.test', $exception->getMessage());
        }

        $this->assertSame(['/torneo'], $this->urls());
    }

    public function test_a_notice_still_queued_is_not_stored_once_an_account_it_names_is_anonymized(): void
    {
        $this->chooseDigest();
        $push = $this->mock(WebPushNotifierInterface::class);
        $push->shouldNotReceive('notify');
        $mails = 0;
        Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$mails): void {
            $mails += $event->channel === 'mail' ? 1 : 0;
        });
        $this->erase($this->ana);

        $this->notice('/la-nombra', [PersonReference::account((string) $this->ana->id)]);
        $this->notice('/es-el-actor', [], actorId: (string) $this->ana->id);
        $this->line('Ana gana', [PersonReference::account((string) $this->ana->id)]);
        $this->owner->notify(new DigestLineTestNotification('example.replies', new MailDigestLineDTO('Ana se ha apuntado', null, (string) $this->ana->id)));

        $this->assertSame([], $this->urls());
        $this->assertSame([], $this->lines());
        // Nor does the line go out as a mail of its own
        $this->assertSame(0, $mails);
    }

    public function test_deactivated_and_unknown_accounts_are_still_named(): void
    {
        $this->ana->delete();

        $this->notice('/desactivada', [PersonReference::account((string) $this->ana->id)]);
        $this->notice('/desconocida', [], actorId: (string) Str::uuid());

        $this->assertSame(['/desactivada', '/desconocida'], $this->urls());
    }

    public function test_a_module_that_declares_nothing_works_as_before(): void
    {
        $this->chooseDigest();
        $this->owner->notify(new SiteTestNotification('example.replies', new SiteNotificationDTO(title: 'Hay algo nuevo', url: '/nuevo')));
        $this->owner->notify(new DigestLineTestNotification('example.replies', new MailDigestLineDTO('Hay algo nuevo')));

        $this->people()->forget([]);

        $this->assertSame(['/nuevo'], $this->urls());
        $this->assertSame(['Hay algo nuevo'], $this->lines());
        $this->assertSame(0, DB::table('site_notification_people')->count());
    }

    public function test_a_module_can_check_whom_its_notices_name_and_that_they_are_forgotten(): void
    {
        $guest = $this->participant();
        $rival = (string) Str::uuid();

        $this->assertNoticeNames([$guest, PersonReference::account($rival)], new SiteNotificationDTO(title: 'Ana gana', url: '/', actorId: $rival, namedPeople: [$guest]));
        $this->assertNoticeNames([$guest], new MailDigestLineDTO('Ana gana', namedPeople: [$guest]));
        $this->keepNoticesNaming($guest);
        $this->people()->forget([$guest]);
        $this->assertNoNoticeNames($guest);
    }

    /**
     * @param  list<PersonReference>  $people
     */
    private function notice(string $url, array $people, ?string $actorId = null, ?string $groupKey = null, bool $private = false): void
    {
        $this->owner->notify(new SiteTestNotification('example.replies', new SiteNotificationDTO(
            title: 'Ana ha ganado',
            url: $url,
            groupKey: $groupKey,
            actorId: $actorId,
            groupedTitle: static fn (SiteNotificationGroupDTO $group): string => 'Ana y '.$group->count,
            private: $private,
            namedPeople: $people,
        )));
    }

    /**
     * @param  list<PersonReference>  $people
     */
    private function line(string $text, array $people): void
    {
        $this->owner->notify(new DigestLineTestNotification('example.replies', new MailDigestLineDTO($text, namedPeople: $people)));
    }

    private function chooseDigest(): void
    {
        $this->app->make(MailPreferenceServiceInterface::class)->update($this->owner, ['example.replies' => MailDelivery::Digest]);
    }

    private function participant(): PersonReference
    {
        return PersonReference::of('tournaments.participant', (string) Str::uuid());
    }

    private function erase(UserModel $user): void
    {
        $this->assertTrue($this->app->make(PersonalDataReaderInterface::class)->eraseFor(PersonalDataSubject::forAccount((string) $user->id))->isRead());
    }

    private function people(): NoticesNamingPeopleInterface
    {
        return $this->app->make(NoticesNamingPeopleInterface::class);
    }

    /**
     * @return list<string>
     */
    private function urls(): array
    {
        /** @var list<string> */
        return SiteNotificationModel::query()->orderBy('url')->pluck('url')->all();
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        /** @var list<string> */
        return DB::table('user_mail_digest_items')->orderBy('line')->pluck('line')->all();
    }
}
