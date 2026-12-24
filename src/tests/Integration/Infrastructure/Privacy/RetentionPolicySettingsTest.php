<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Privacy;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Privacy\Services\RetentionPolicySettingsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\InvalidRetentionSettingException;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionSetting;
use App\Infrastructure\Persistence\Eloquent\Models\PrivacyRetentionChangeModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Privacy\RetentionSettingsStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Changing the retention periods from «Privacidad» (core#1056): bounds checked on the server, only
 * three periods may be switched off and only once whoever does it accepts it, and every change is
 * kept with who made it.
 */
final class RetentionPolicySettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private string $actorId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actorId = (string) UserModel::factory()->admin()->create()->id;
    }

    public function test_current_gives_every_period_with_its_default_before_any_choice(): void
    {
        $current = $this->settings()->current();

        $this->assertSame(array_map(static fn (RetentionPeriodKey $key): string => $key->value, RetentionPeriodKey::cases()), array_keys($current));
        foreach (RetentionPeriodKey::cases() as $key) {
            $this->assertEquals(new RetentionSetting($key->defaultAmount(), true), $current[$key->value]);
        }
    }

    public function test_saving_changes_the_policy_and_records_each_change(): void
    {
        $log = Log::spy();

        $changed = $this->save([
            'deletion_grace' => new RetentionSetting(21, true),
            'former_members' => new RetentionSetting(6, true),
        ], $this->actorId, false);

        $this->assertSame([RetentionPeriodKey::DeletionGrace], $changed);
        $this->assertSame(21, app(RetentionPolicyInterface::class)->deletionGrace()->amount);

        $entry = PrivacyRetentionChangeModel::query()->sole();
        $this->assertSame('deletion_grace', $entry->period);
        $this->assertSame(14, $entry->previous_amount);
        $this->assertSame(21, $entry->new_amount);
        $this->assertSame($this->actorId, $entry->actor_id);

        $log->shouldHaveReceived('info')
            ->once()
            ->with('Retention period changed', ['actor_id' => $this->actorId, 'period' => 'deletion_grace']);
    }

    public function test_saving_the_same_values_records_nothing(): void
    {
        $changed = $this->save($this->settings()->current(), $this->actorId, false);

        $this->assertSame([], $changed);
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_a_value_out_of_bounds_is_refused_and_nothing_is_saved(): void
    {
        foreach ([[RetentionPeriodKey::DeletionGrace, 6], [RetentionPeriodKey::DeletionGrace, 31], [RetentionPeriodKey::GuestAnonymization, 29], [RetentionPeriodKey::FormerMembers, 16]] as [$key, $amount]) {
            try {
                $this->save([$key->value => new RetentionSetting($amount, true)], $this->actorId, false);
                $this->fail("{$key->value} took {$amount}");
            } catch (InvalidRetentionSettingException $exception) {
                $this->assertSame($key, $exception->period);
            }
        }

        $this->assertNull(app(SettingsServiceInterface::class)->getStored(RetentionSettingsStore::SETTING_KEY));
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_the_periods_that_protect_the_person_may_not_be_switched_off(): void
    {
        foreach ([RetentionPeriodKey::InactivityNotice, RetentionPeriodKey::DeletionGrace, RetentionPeriodKey::EmailLog, RetentionPeriodKey::CookieConsentLog, RetentionPeriodKey::ArchivedContacts, RetentionPeriodKey::DataRequests] as $key) {
            try {
                $this->save([$key->value => new RetentionSetting($key->defaultAmount(), false)], $this->actorId, true);
                $this->fail("{$key->value} was switched off");
            } catch (InvalidRetentionSettingException $exception) {
                $this->assertSame($key, $exception->period);
            }
        }

        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_switching_a_period_off_needs_it_accepted(): void
    {
        try {
            $this->save(['guest_anonymization' => new RetentionSetting(90, false)], $this->actorId, false);
            $this->fail('A period was switched off without accepting it');
        } catch (InvalidRetentionSettingException $exception) {
            $this->assertSame(RetentionPeriodKey::GuestAnonymization, $exception->period);
        }
        $this->assertNotNull(app(RetentionPolicyInterface::class)->guestAnonymization());

        $changed = $this->save(['guest_anonymization' => new RetentionSetting(90, false)], $this->actorId, true);

        $this->assertSame([RetentionPeriodKey::GuestAnonymization], $changed);
        $this->assertNull(app(RetentionPolicyInterface::class)->guestAnonymization());
        $entry = PrivacyRetentionChangeModel::query()->sole();
        $this->assertSame(90, $entry->previous_amount);
        $this->assertNull($entry->new_amount);
    }

    /** core#1236 */
    public function test_former_members_can_be_switched_off_and_back_on_only_accepting_it(): void
    {
        $off = ['former_members' => new RetentionSetting(6, false)];
        $this->assertNotAccepted(RetentionPeriodKey::FormerMembers, $off);
        $this->assertSame(6, app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::FormerMembers)?->amount);

        $this->assertSame([RetentionPeriodKey::FormerMembers], $this->save($off, $this->actorId, true));
        $this->assertNull(app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::FormerMembers));

        // Back on, even with the longest one: whoever left before it loses their record that night
        $this->assertNotAccepted(RetentionPeriodKey::FormerMembers, ['former_members' => new RetentionSetting(15, true)]);
        $this->assertNull(app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::FormerMembers));

        $this->save(['former_members' => new RetentionSetting(15, true)], $this->actorId, true);
        $this->assertSame(15, app(RetentionPolicyInterface::class)->formerMembers()->amount);
        $this->assertSame(
            [[6, null, $this->actorId], [null, 15, $this->actorId]],
            PrivacyRetentionChangeModel::query()->orderBy('id')->get()->map(static fn (PrivacyRetentionChangeModel $entry): array => [$entry->previous_amount, $entry->new_amount, $entry->actor_id])->all(),
        );
    }

    public function test_shortening_a_period_that_erases_needs_it_accepted(): void
    {
        $shorter = ['email_log' => new RetentionSetting(31, true)];

        $this->assertNotAccepted(RetentionPeriodKey::EmailLog, $shorter);
        $this->assertSame(90, app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::EmailLog)?->amount);
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());

        $this->assertSame([RetentionPeriodKey::EmailLog], $this->save($shorter, $this->actorId, true));
        $this->assertSame(31, app(RetentionPolicyInterface::class)->period(RetentionPeriodKey::EmailLog)->amount);
    }

    /** Everything kept while it was off is past the period at once */
    public function test_switching_a_period_back_on_needs_it_accepted_whatever_its_amount(): void
    {
        $this->save(['guest_anonymization' => new RetentionSetting(90, false)], $this->actorId, true);

        $this->assertNotAccepted(RetentionPeriodKey::GuestAnonymization, ['guest_anonymization' => new RetentionSetting(730, true)]);
        $this->assertNull(app(RetentionPolicyInterface::class)->guestAnonymization());
    }

    public function test_lengthening_or_shortening_what_erases_nothing_kept_needs_no_acceptance(): void
    {
        $changed = $this->save([
            'inactivity_notice' => new RetentionSetting(7, true),
            'deletion_grace' => new RetentionSetting(7, true),
            'email_log' => new RetentionSetting(120, true),
        ], $this->actorId, false);

        $this->assertCount(3, $changed);
    }

    /** A site that goes back to an earlier version keeps what it chose for a period only the later one knows */
    public function test_a_stored_period_this_version_does_not_know_is_kept(): void
    {
        $later = ['amount' => 5, 'enabled' => true];
        app(SettingsServiceInterface::class)->set(RetentionSettingsStore::SETTING_KEY, (string) json_encode(['version' => 1, 'periods' => ['a_later_period' => $later]]));

        $this->save(['deletion_grace' => new RetentionSetting(21, true)], $this->actorId, false);

        $stored = json_decode((string) app(SettingsServiceInterface::class)->getStored(RetentionSettingsStore::SETTING_KEY), true);
        $this->assertSame($later, $stored['periods']['a_later_period']);
        $this->assertSame(21, $stored['periods']['deletion_grace']['amount']);
    }

    public function test_a_period_switched_off_keeps_its_amount_and_needs_no_acceptance_to_stay_off(): void
    {
        $this->save(['account_inactivity' => new RetentionSetting(3, true)], $this->actorId, false);
        $this->save(['account_inactivity' => new RetentionSetting(3, false)], $this->actorId, true);

        // An amount sent while it stays off is ignored: the stored one waits for it to come back
        $changed = $this->save(['account_inactivity' => new RetentionSetting(9, false)], $this->actorId, false);
        $this->assertSame([], $changed);
        $this->assertEquals(new RetentionSetting(3, false), $this->settings()->current()['account_inactivity']);

        $this->save(['account_inactivity' => new RetentionSetting(3, true)], $this->actorId, true);
        $this->assertSame(3, app(RetentionPolicyInterface::class)->accountInactivity()?->amount);
        $this->assertSame(
            [[2, 3], [3, null], [null, 3]],
            PrivacyRetentionChangeModel::query()->orderBy('id')->get()->map(static fn (PrivacyRetentionChangeModel $entry): array => [$entry->previous_amount, $entry->new_amount])->all(),
        );
    }

    public function test_a_period_changed_since_it_was_read_is_refused(): void
    {
        $read = $this->settings()->current();
        // Somebody else switches the guests' period off meanwhile
        $this->save(['guest_anonymization' => new RetentionSetting(90, false)], $this->actorId, true);

        try {
            $this->settings()->save(['guest_anonymization' => new RetentionSetting(120, true)], $this->actorId, false, $read);
            $this->fail('A period changed meanwhile was saved over');
        } catch (InvalidRetentionSettingException $exception) {
            $this->assertSame(RetentionPeriodKey::GuestAnonymization, $exception->period);
            $this->assertSame('changed_meanwhile', $exception->reason);
        }

        $this->assertNull(app(RetentionPolicyInterface::class)->guestAnonymization());
        $this->assertSame(1, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_only_the_periods_given_are_compared_and_saved(): void
    {
        $read = $this->settings()->current();
        $this->save(['guest_anonymization' => new RetentionSetting(90, false)], $this->actorId, true);

        // Another period, read before that change: saved, and the guests' one stays off
        $changed = $this->settings()->save(['deletion_grace' => new RetentionSetting(21, true)], $this->actorId, false, $read);

        $this->assertSame([RetentionPeriodKey::DeletionGrace], $changed);
        $this->assertNull(app(RetentionPolicyInterface::class)->guestAnonymization());
        $this->assertSame(21, app(RetentionPolicyInterface::class)->deletionGrace()->amount);
    }

    public function test_a_period_given_without_what_was_read_of_it_is_refused(): void
    {
        $this->expectException(InvalidRetentionSettingException::class);

        $this->settings()->save(['deletion_grace' => new RetentionSetting(21, true)], $this->actorId, false, []);
    }

    public function test_the_first_save_finds_its_row_already_created_by_another(): void
    {
        // A save that won the race for the first row left it empty, then this one runs
        SettingModel::query()->create(['key' => RetentionSettingsStore::SETTING_KEY, 'value' => null]);

        $changed = $this->save(['deletion_grace' => new RetentionSetting(21, true)], $this->actorId, false);

        $this->assertSame([RetentionPeriodKey::DeletionGrace], $changed);
        $this->assertSame(1, SettingModel::query()->where('key', RetentionSettingsStore::SETTING_KEY)->count());
    }

    public function test_an_unknown_period_is_refused(): void
    {
        $this->expectException(InvalidRetentionSettingException::class);

        $this->save(['forever' => new RetentionSetting(1, true)], $this->actorId, false);
    }

    public function test_nothing_is_saved_over_a_stored_value_it_cannot_read(): void
    {
        app(SettingsServiceInterface::class)->set(RetentionSettingsStore::SETTING_KEY, 'not json');

        try {
            $this->settings()->save(['deletion_grace' => new RetentionSetting(21, true)], $this->actorId, false, [
                'deletion_grace' => RetentionSetting::defaultFor(RetentionPeriodKey::DeletionGrace),
            ]);
            $this->fail('Saved over an unreadable policy');
        } catch (RetentionPolicyUnavailableException) {
            // expected
        }

        $this->assertSame('not json', app(SettingsServiceInterface::class)->getStored(RetentionSettingsStore::SETTING_KEY));
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    /**
     * @param  array<string, RetentionSetting>  $settings
     */
    private function assertNotAccepted(RetentionPeriodKey $period, array $settings): void
    {
        try {
            $this->save($settings, $this->actorId, false);
            $this->fail("{$period->value} was saved without accepting it");
        } catch (InvalidRetentionSettingException $exception) {
            $this->assertSame('not_accepted', $exception->reason);
            $this->assertSame($period, $exception->period);
        }
    }

    /**
     * Saves as a page that read the periods just before.
     *
     * @param  array<string, RetentionSetting>  $settings
     * @return list<RetentionPeriodKey>
     */
    private function save(array $settings, string $actorId, bool $riskAccepted): array
    {
        return $this->settings()->save($settings, $actorId, $riskAccepted, $this->settings()->current());
    }

    private function settings(): RetentionPolicySettingsInterface
    {
        return app(RetentionPolicySettingsInterface::class);
    }
}
