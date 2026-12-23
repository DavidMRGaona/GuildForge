<?php

declare(strict_types=1);

namespace Tests\Unit\Testing;

use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * The modules' test double answers as the real policy does (core#1236): a module that still reads
 * former members with the old method meets in its tests what it would meet on a site.
 */
final class FakeRetentionPolicyTest extends TestCase
{
    public function test_former_members_can_be_switched_off(): void
    {
        $policy = FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::FormerMembers);

        $this->assertNull($policy->period(RetentionPeriodKey::FormerMembers));

        try {
            $policy->formerMembers();
            $this->fail('A period was given for one switched off');
        } catch (RetentionPolicyUnavailableException $exception) {
            $this->assertSame('switched_off', $exception->reason);
        }
    }

    public function test_while_on_both_methods_answer_the_same(): void
    {
        $policy = FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::FormerMembers, 8);

        $this->assertSame(8, $policy->formerMembers()->amount);
        $this->assertEquals($policy->formerMembers(), $policy->period(RetentionPeriodKey::FormerMembers));
    }

    public function test_what_no_site_can_switch_off_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::DeletionGrace);
    }
}
