<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersonReferenceTest extends TestCase
{
    private const string ID = '0193b1f0-5c1e-7a11-8a55-0242ac120002';

    public function test_an_account_and_a_record_of_a_module_have_a_value_to_store(): void
    {
        $account = PersonReference::account(strtoupper(self::ID));
        $participant = PersonReference::of('event-registrations.guest_registration', self::ID);

        $this->assertSame('core.account:'.self::ID, $account->value());
        $this->assertSame(self::ID, $account->accountId());
        $this->assertSame('event-registrations.guest_registration:'.self::ID, $participant->value());
        $this->assertNull($participant->accountId());
        $this->assertTrue($account->isValid());
        $this->assertTrue($participant->isValid());
    }

    public function test_a_guest_has_no_account_which_is_no_mistake(): void
    {
        $absent = PersonReference::account(null);

        $this->assertTrue($absent->isAbsent());
        $this->assertFalse($absent->isValid());
        $this->assertNull($absent->problem);
        $this->assertNull($absent->value());
        $this->assertNull($absent->accountId());
        $this->assertFalse(PersonReference::account(self::ID)->isAbsent());
        $this->assertFalse(PersonReference::account('')->isAbsent());
    }

    public function test_the_longest_reference_fits_its_column(): void
    {
        $value = PersonReference::of('a.'.str_repeat('b', 98), self::ID)->value();

        $this->assertSame(PersonReference::MAX_LENGTH, strlen((string) $value));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'an email as the id' => ['tournaments.participant', 'ana@example.test', 'id'];
        yield 'a name as the id' => ['tournaments.participant', 'Ana', 'id'];
        yield 'a digest of an email' => ['tournaments.participant', hash('sha256', 'ana@example.test'), 'id'];
        yield 'a telephone number' => ['tournaments.participant', '600000000', 'id'];
        yield 'an id with a line break' => ['tournaments.participant', self::ID."\n", 'id'];
        yield 'an empty id' => ['tournaments.participant', '', 'id'];
        yield 'a type without its owner' => ['participant', self::ID, 'type'];
        yield 'an email as the type' => ['ana@example.test', self::ID, 'type'];
        yield 'a type that is too long' => ['a.'.str_repeat('b', 99), self::ID, 'type'];
    }

    #[DataProvider('invalid')]
    public function test_an_invalid_one_never_throws_nor_keeps_what_it_was_given(string $type, string $id, string $problem): void
    {
        $reference = PersonReference::of($type, $id);

        $this->assertFalse($reference->isValid());
        $this->assertNull($reference->value());
        $this->assertSame($problem, $reference->problem);
        $this->assertStringNotContainsString('ana@example.test', print_r($reference, true).serialize($reference));
        $this->assertStringNotContainsString('600000000', print_r($reference, true));
    }
}
