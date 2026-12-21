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
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Privacy\RetentionSettingsStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Changing the retention periods from «Privacidad» (core#1056): bounds checked on the server, only
 * two periods may be switched off and only once whoever does it accepts it, and every change is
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

        $changed = $this->settings()->save([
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
        $changed = $this->settings()->save($this->settings()->current(), $this->actorId, false);

        $this->assertSame([], $changed);
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_a_value_out_of_bounds_is_refused_and_nothing_is_saved(): void
    {
        foreach ([[RetentionPeriodKey::DeletionGrace, 6], [RetentionPeriodKey::DeletionGrace, 31], [RetentionPeriodKey::GuestAnonymization, 29], [RetentionPeriodKey::FormerMembers, 16]] as [$key, $amount]) {
            try {
                $this->settings()->save([$key->value => new RetentionSetting($amount, true)], $this->actorId, false);
                $this->fail("{$key->value} took {$amount}");
            } catch (InvalidRetentionSettingException $exception) {
                $this->assertSame($key, $exception->period);
            }
        }

        $this->assertNull(app(SettingsServiceInterface::class)->getStored(RetentionSettingsStore::SETTING_KEY));
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    public function test_only_guests_and_inactivity_may_be_switched_off(): void
    {
        foreach ([RetentionPeriodKey::InactivityNotice, RetentionPeriodKey::DeletionGrace, RetentionPeriodKey::FormerMembers] as $key) {
            try {
                $this->settings()->save([$key->value => new RetentionSetting($key->defaultAmount(), false)], $this->actorId, true);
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
            $this->settings()->save(['guest_anonymization' => new RetentionSetting(90, false)], $this->actorId, false);
            $this->fail('A period was switched off without accepting it');
        } catch (InvalidRetentionSettingException $exception) {
            $this->assertSame(RetentionPeriodKey::GuestAnonymization, $exception->period);
        }
        $this->assertNotNull(app(RetentionPolicyInterface::class)->guestAnonymization());

        $changed = $this->settings()->save(['guest_anonymization' => new RetentionSetting(90, false)], $this->actorId, true);

        $this->assertSame([RetentionPeriodKey::GuestAnonymization], $changed);
        $this->assertNull(app(RetentionPolicyInterface::class)->guestAnonymization());
        $entry = PrivacyRetentionChangeModel::query()->sole();
        $this->assertSame(90, $entry->previous_amount);
        $this->assertNull($entry->new_amount);
    }

    public function test_a_period_switched_off_keeps_its_amount_and_needs_no_acceptance_to_stay_off(): void
    {
        $this->settings()->save(['account_inactivity' => new RetentionSetting(3, true)], $this->actorId, false);
        $this->settings()->save(['account_inactivity' => new RetentionSetting(3, false)], $this->actorId, true);

        // An amount sent while it stays off is ignored: the stored one waits for it to come back
        $changed = $this->settings()->save(['account_inactivity' => new RetentionSetting(9, false)], $this->actorId, false);
        $this->assertSame([], $changed);
        $this->assertEquals(new RetentionSetting(3, false), $this->settings()->current()['account_inactivity']);

        $this->settings()->save(['account_inactivity' => new RetentionSetting(3, true)], $this->actorId, false);
        $this->assertSame(3, app(RetentionPolicyInterface::class)->accountInactivity()?->amount);
        $this->assertSame(
            [[2, 3], [3, null], [null, 3]],
            PrivacyRetentionChangeModel::query()->orderBy('id')->get()->map(static fn (PrivacyRetentionChangeModel $entry): array => [$entry->previous_amount, $entry->new_amount])->all(),
        );
    }

    public function test_an_unknown_period_is_refused(): void
    {
        $this->expectException(InvalidRetentionSettingException::class);

        $this->settings()->save(['forever' => new RetentionSetting(1, true)], $this->actorId, false);
    }

    public function test_nothing_is_saved_over_a_stored_value_it_cannot_read(): void
    {
        app(SettingsServiceInterface::class)->set(RetentionSettingsStore::SETTING_KEY, 'not json');

        try {
            $this->settings()->save(['deletion_grace' => new RetentionSetting(21, true)], $this->actorId, false);
            $this->fail('Saved over an unreadable policy');
        } catch (RetentionPolicyUnavailableException) {
            // expected
        }

        $this->assertSame('not json', app(SettingsServiceInterface::class)->getStored(RetentionSettingsStore::SETTING_KEY));
        $this->assertSame(0, PrivacyRetentionChangeModel::query()->count());
    }

    private function settings(): RetentionPolicySettingsInterface
    {
        return app(RetentionPolicySettingsInterface::class);
    }
}
