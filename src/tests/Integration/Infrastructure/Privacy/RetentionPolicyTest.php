<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Privacy;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Enums\RetentionUnit;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Privacy\RetentionSettingsStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What modules and the core read before keeping or erasing personal data (core#1056). A period
 * switched off is null; a policy that cannot be read throws, so nobody erases with a guess.
 */
final class RetentionPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_without_a_stored_choice_every_period_is_its_default(): void
    {
        $policy = app(RetentionPolicyInterface::class);

        $this->assertEquals(new RetentionPeriod(90, RetentionUnit::Days), $policy->guestAnonymization());
        $this->assertEquals(new RetentionPeriod(2, RetentionUnit::Years), $policy->accountInactivity());
        $this->assertEquals(new RetentionPeriod(30, RetentionUnit::Days), $policy->inactivityNotice());
        $this->assertEquals(new RetentionPeriod(14, RetentionUnit::Days), $policy->deletionGrace());
        $this->assertEquals(new RetentionPeriod(6, RetentionUnit::Years), $policy->formerMembers());
    }

    public function test_it_reads_what_the_site_chose_and_null_for_a_period_switched_off(): void
    {
        $this->store([
            'guest_anonymization' => ['amount' => 120, 'enabled' => false],
            'account_inactivity' => ['amount' => 3, 'enabled' => true],
            'deletion_grace' => ['amount' => 21, 'enabled' => true],
        ]);
        $policy = app(RetentionPolicyInterface::class);

        $this->assertNull($policy->guestAnonymization());
        $this->assertNull($policy->period(RetentionPeriodKey::GuestAnonymization));
        $this->assertEquals(new RetentionPeriod(3, RetentionUnit::Years), $policy->accountInactivity());
        $this->assertEquals(new RetentionPeriod(21, RetentionUnit::Days), $policy->deletionGrace());
        // A period never chosen keeps its default
        $this->assertEquals(new RetentionPeriod(6, RetentionUnit::Years), $policy->formerMembers());
    }

    public function test_former_members_answer_the_same_by_either_method_while_the_period_is_on(): void
    {
        $policy = app(RetentionPolicyInterface::class);
        $this->assertEquals($policy->formerMembers(), $policy->period(RetentionPeriodKey::FormerMembers));

        $this->store(['former_members' => ['amount' => 9, 'enabled' => true]]);

        $this->assertEquals(new RetentionPeriod(9, RetentionUnit::Years), $policy->formerMembers());
        $this->assertEquals($policy->formerMembers(), $policy->period(RetentionPeriodKey::FormerMembers));
    }

    /**
     * core#1236: the type of formerMembers() has no room for «off», and modules released before it could
     * be off rely on that type. They are stopped, so they erase nothing; it is no failure, so nothing warns.
     */
    public function test_former_members_switched_off_are_null_by_period_and_stop_whoever_asks_the_old_way(): void
    {
        $this->store(['former_members' => ['amount' => 6, 'enabled' => false]]);
        $log = Log::spy();
        $policy = app(RetentionPolicyInterface::class);

        $this->assertNull($policy->period(RetentionPeriodKey::FormerMembers));

        try {
            $policy->formerMembers();
            $this->fail('A period was given for one switched off');
        } catch (RetentionPolicyUnavailableException $exception) {
            $this->assertSame('switched_off', $exception->reason);
            $this->assertNull($exception->getPrevious());
        }

        $log->shouldNotHaveReceived('warning');
        // The other periods are read as usual
        $this->assertSame(14, $policy->deletionGrace()->amount);
    }

    /** Sites that chose their periods before core#1140, core#1141 and core#1194 have a row without them */
    public function test_a_row_saved_before_a_period_existed_reads_its_default(): void
    {
        $this->store([
            'guest_anonymization' => ['amount' => 120, 'enabled' => false],
            'account_inactivity' => ['amount' => 3, 'enabled' => true],
            'inactivity_notice' => ['amount' => 30, 'enabled' => true],
            'deletion_grace' => ['amount' => 21, 'enabled' => true],
            'former_members' => ['amount' => 6, 'enabled' => true],
        ]);
        $policy = app(RetentionPolicyInterface::class);

        $this->assertEquals(new RetentionPeriod(90, RetentionUnit::Days), $policy->period(RetentionPeriodKey::EmailLog));
        $this->assertEquals(new RetentionPeriod(3, RetentionUnit::Years), $policy->period(RetentionPeriodKey::CookieConsentLog));
        $this->assertEquals(new RetentionPeriod(2, RetentionUnit::Years), $policy->period(RetentionPeriodKey::ArchivedContacts));
        $this->assertEquals(new RetentionPeriod(3, RetentionUnit::Years), $policy->period(RetentionPeriodKey::DataRequests));
        $this->assertEquals(new RetentionPeriod(3, RetentionUnit::Years), $policy->period(RetentionPeriodKey::InternalLogs));
        $this->assertEquals(new RetentionPeriod(10, RetentionUnit::Years), $policy->period(RetentionPeriodKey::AccountingRecords));
        $this->assertNull($policy->guestAnonymization());
        $this->assertSame(21, $policy->deletionGrace()->amount);
    }

    public function test_a_row_without_a_value_means_nothing_was_chosen_yet(): void
    {
        SettingModel::query()->create(['key' => RetentionSettingsStore::SETTING_KEY, 'value' => null]);

        $this->assertEquals(new RetentionPeriod(90, RetentionUnit::Days), app(RetentionPolicyInterface::class)->guestAnonymization());
    }

    public function test_a_period_not_stored_yet_takes_its_default_and_unknown_ones_are_ignored(): void
    {
        $this->store(['some_future_period' => ['amount' => 5, 'enabled' => true]]);

        $this->assertEquals(new RetentionPeriod(14, RetentionUnit::Days), app(RetentionPolicyInterface::class)->deletionGrace());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadableValues(): array
    {
        return [
            'not json' => ['{"version":1,'],
            'not an object' => ['[1,2]'],
            'another version' => [(string) json_encode(['version' => 2, 'periods' => []])],
            'no periods' => [(string) json_encode(['version' => 1])],
            'amount as text' => [(string) json_encode(['version' => 1, 'periods' => ['deletion_grace' => ['amount' => '14', 'enabled' => true]]])],
            'below the minimum' => [(string) json_encode(['version' => 1, 'periods' => ['deletion_grace' => ['amount' => 3, 'enabled' => true]]])],
            'above the maximum' => [(string) json_encode(['version' => 1, 'periods' => ['guest_anonymization' => ['amount' => 9999, 'enabled' => true]]])],
            'switched off where it may not be' => [(string) json_encode(['version' => 1, 'periods' => ['deletion_grace' => ['amount' => 14, 'enabled' => false]]])],
            'switch missing' => [(string) json_encode(['version' => 1, 'periods' => ['deletion_grace' => ['amount' => 14]]])],
        ];
    }

    #[DataProvider('unreadableValues')]
    public function test_a_stored_value_it_cannot_trust_throws_for_every_period(string $stored): void
    {
        app(SettingsServiceInterface::class)->set(RetentionSettingsStore::SETTING_KEY, $stored);
        $policy = app(RetentionPolicyInterface::class);

        foreach (RetentionPeriodKey::cases() as $key) {
            try {
                $policy->period($key);
                $this->fail("{$key->value} was read from an untrustworthy value");
            } catch (RetentionPolicyUnavailableException $exception) {
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    public function test_a_failing_read_throws_without_its_cause_and_warns_once_a_day(): void
    {
        Schema::drop('settings');
        $log = Log::spy();

        $policy = app(RetentionPolicyInterface::class);
        for ($i = 0; $i < 3; $i++) {
            try {
                $policy->deletionGrace();
                $this->fail('A period was read without its settings');
            } catch (RetentionPolicyUnavailableException $exception) {
                $this->assertNull($exception->getPrevious());
            }
        }

        $log->shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool => $message === 'The retention policy could not be read'
                && $context['reason'] === 'unreadable'
                && array_keys($context) === ['reason', 'exception']);
    }

    public function test_an_untrustworthy_value_is_warned_without_the_value(): void
    {
        app(SettingsServiceInterface::class)->set(RetentionSettingsStore::SETTING_KEY, '{"secret":');
        $log = Log::spy();

        try {
            app(RetentionPolicyInterface::class)->formerMembers();
        } catch (RetentionPolicyUnavailableException) {
            // expected
        }

        $log->shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool => $context === ['reason' => 'malformed']);
    }

    /**
     * @param  array<string, array{amount: int, enabled: bool}>  $periods
     */
    private function store(array $periods): void
    {
        app(SettingsServiceInterface::class)->set(
            RetentionSettingsStore::SETTING_KEY,
            (string) json_encode(['version' => 1, 'periods' => $periods]),
        );
    }
}
