<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Modules\ValueObjects;

use App\Domain\Modules\ValueObjects\CoreTableRegistry;
use PHPUnit\Framework\TestCase;

final class CoreTableRegistryTest extends TestCase
{
    public function test_it_returns_all_core_tables(): void
    {
        $registry = new CoreTableRegistry;

        $tables = $registry->all();

        $this->assertCount(41, $tables);
    }

    public function test_modules_cannot_touch_the_two_factor_secrets(): void
    {
        $this->assertTrue((new CoreTableRegistry)->isCore('user_two_factor'));
    }

    public function test_modules_cannot_touch_the_accounts_on_their_way_out(): void
    {
        $this->assertTrue((new CoreTableRegistry)->isCore('account_deletions'));
        $this->assertTrue((new CoreTableRegistry)->isCore('account_deactivation_reasons'));
        $this->assertTrue((new CoreTableRegistry)->isCore('account_inactivity_notices'));
        $this->assertTrue((new CoreTableRegistry)->isCore('deactivated_accounts'));
    }

    public function test_modules_cannot_touch_what_was_kept_of_the_privacy_policy(): void
    {
        $this->assertTrue((new CoreTableRegistry)->isCore('kept_policy_pieces'));
    }

    public function test_it_identifies_core_table(): void
    {
        $registry = new CoreTableRegistry;

        $this->assertTrue($registry->isCore('users'));
    }

    public function test_it_identifies_non_core_table(): void
    {
        $registry = new CoreTableRegistry;

        $this->assertFalse($registry->isCore('gametables_games'));
    }

    public function test_module_prefixed_tables_are_not_core(): void
    {
        $registry = new CoreTableRegistry;

        $this->assertFalse($registry->isCore('bookings_rooms'));
    }
}
