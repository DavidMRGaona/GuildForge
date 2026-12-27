<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Privacy;

use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Enums\RetentionUnit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The retention periods of the privacy policy (core#1056): their default, bounds and whether
 * they may be switched off, as the issue fixes them.
 */
final class RetentionPeriodKeyTest extends TestCase
{
    /**
     * @return array<string, array{RetentionPeriodKey, RetentionUnit, int, int, int, bool}>
     */
    public static function periods(): array
    {
        return [
            'guests' => [RetentionPeriodKey::GuestAnonymization, RetentionUnit::Days, 90, 30, 730, true],
            'inactivity' => [RetentionPeriodKey::AccountInactivity, RetentionUnit::Years, 2, 1, 10, true],
            'inactivity notice' => [RetentionPeriodKey::InactivityNotice, RetentionUnit::Days, 30, 7, 90, false],
            'deletion grace' => [RetentionPeriodKey::DeletionGrace, RetentionUnit::Days, 14, 7, 30, false],
            'former members' => [RetentionPeriodKey::FormerMembers, RetentionUnit::Years, 6, 1, 15, true],
            'log of mails sent' => [RetentionPeriodKey::EmailLog, RetentionUnit::Days, 90, 31, 730, false],
            'log of cookie choices' => [RetentionPeriodKey::CookieConsentLog, RetentionUnit::Years, 3, 1, 6, false],
            'archived contacts' => [RetentionPeriodKey::ArchivedContacts, RetentionUnit::Years, 2, 1, 6, false],
            'data requests' => [RetentionPeriodKey::DataRequests, RetentionUnit::Years, 3, 1, 6, false],
            'internal logs' => [RetentionPeriodKey::InternalLogs, RetentionUnit::Years, 3, 1, 6, true],
            'accounting records' => [RetentionPeriodKey::AccountingRecords, RetentionUnit::Years, 10, 6, 15, true],
        ];
    }

    #[DataProvider('periods')]
    public function test_each_period_has_its_default_bounds_and_switch(
        RetentionPeriodKey $key,
        RetentionUnit $unit,
        int $default,
        int $minimum,
        int $maximum,
        bool $canBeDisabled,
    ): void {
        $this->assertSame($unit, $key->unit());
        $this->assertSame($default, $key->defaultAmount());
        $this->assertSame($minimum, $key->minimum());
        $this->assertSame($maximum, $key->maximum());
        $this->assertSame($canBeDisabled, $key->canBeDisabled());

        $this->assertTrue($key->allows($minimum));
        $this->assertTrue($key->allows($maximum));
        $this->assertTrue($key->allows($default));
        $this->assertFalse($key->allows($minimum - 1));
        $this->assertFalse($key->allows($maximum + 1));
    }

    /**
     * Stored in the settings row and the change history: they never change.
     *
     * @return array<string, array{string, RetentionPeriodKey}>
     */
    public static function storedKeys(): array
    {
        return [
            'guests' => ['guest_anonymization', RetentionPeriodKey::GuestAnonymization],
            'inactivity' => ['account_inactivity', RetentionPeriodKey::AccountInactivity],
            'inactivity notice' => ['inactivity_notice', RetentionPeriodKey::InactivityNotice],
            'deletion grace' => ['deletion_grace', RetentionPeriodKey::DeletionGrace],
            'former members' => ['former_members', RetentionPeriodKey::FormerMembers],
            'log of mails sent' => ['email_log', RetentionPeriodKey::EmailLog],
            'log of cookie choices' => ['cookie_consent_log', RetentionPeriodKey::CookieConsentLog],
            'archived contacts' => ['archived_contacts', RetentionPeriodKey::ArchivedContacts],
            'data requests' => ['data_requests', RetentionPeriodKey::DataRequests],
            'internal logs' => ['internal_logs', RetentionPeriodKey::InternalLogs],
            'accounting records' => ['accounting_records', RetentionPeriodKey::AccountingRecords],
        ];
    }

    #[DataProvider('storedKeys')]
    public function test_each_period_keeps_its_stored_key(string $stored, RetentionPeriodKey $key): void
    {
        $this->assertSame($key, RetentionPeriodKey::from($stored));
    }

    /**
     * @return array<string, array{RetentionPeriodKey, bool}>
     */
    public static function shortening(): array
    {
        return [
            'guests' => [RetentionPeriodKey::GuestAnonymization, true],
            'inactivity' => [RetentionPeriodKey::AccountInactivity, true],
            // Only when somebody is told
            'inactivity notice' => [RetentionPeriodKey::InactivityNotice, false],
            // Each account keeps the day it was given when it asked to leave
            'deletion grace' => [RetentionPeriodKey::DeletionGrace, false],
            'former members' => [RetentionPeriodKey::FormerMembers, true],
            'log of mails sent' => [RetentionPeriodKey::EmailLog, true],
            'log of cookie choices' => [RetentionPeriodKey::CookieConsentLog, true],
            'archived contacts' => [RetentionPeriodKey::ArchivedContacts, true],
            'data requests' => [RetentionPeriodKey::DataRequests, true],
            'internal logs' => [RetentionPeriodKey::InternalLogs, true],
            'accounting records' => [RetentionPeriodKey::AccountingRecords, true],
        ];
    }

    #[DataProvider('shortening')]
    public function test_it_tells_whether_shortening_it_erases_what_is_already_kept(RetentionPeriodKey $key, bool $erases): void
    {
        $this->assertSame($erases, $key->shorteningErases());
    }
}
