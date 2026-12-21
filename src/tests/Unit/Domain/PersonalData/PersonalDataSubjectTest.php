<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersonalDataSubjectTest extends TestCase
{
    public function test_an_account_is_read_in_lower_case(): void
    {
        $subject = PersonalDataSubject::forAccount('9F1C2B7E-1D2A-4C3B-8E4F-5A6B7C8D9E0F');

        $this->assertTrue($subject->isAccount());
        $this->assertSame('9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f', $subject->userId());
        $this->assertNull($subject->email());
    }

    public function test_an_account_may_carry_its_verified_email_normalised(): void
    {
        $subject = PersonalDataSubject::forAccount('9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f', '  Ana.Lopez@Example.ORG ');

        $this->assertSame('ana.lopez@example.org', $subject->email());
    }

    public function test_an_email_subject_has_no_account(): void
    {
        $subject = PersonalDataSubject::forEmail(" Guest@Example.org\t");

        $this->assertFalse($subject->isAccount());
        $this->assertNull($subject->userId());
        $this->assertSame('guest@example.org', $subject->email());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notAccounts(): iterable
    {
        yield 'empty' => [''];
        yield 'not a uuid' => ['123'];
        yield 'uuid with spaces' => [' 9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f'];
    }

    #[DataProvider('notAccounts')]
    public function test_an_account_needs_a_uuid(string $id): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonalDataSubject::forAccount($id);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notAddresses(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'no at' => ['guest.example.org'];
        yield 'two addresses' => ['a@example.org b@example.org'];
    }

    #[DataProvider('notAddresses')]
    public function test_an_email_subject_needs_an_address(string $email): void
    {
        $this->expectException(InvalidArgumentException::class);

        PersonalDataSubject::forEmail($email);
    }

    public function test_an_invalid_address_never_reaches_the_message(): void
    {
        try {
            PersonalDataSubject::forEmail('not an address of somebody');
            $this->fail('An invalid address must be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString('somebody', $exception->getMessage());
        }

        try {
            PersonalDataSubject::forAccount('9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f', 'secret-person');
            $this->fail('An invalid address must be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringNotContainsString('secret-person', $exception->getMessage());
        }
    }

    public function test_stored_addresses_are_compared_without_case_or_spaces(): void
    {
        $subject = PersonalDataSubject::forEmail('guest@example.org');

        $this->assertTrue($subject->matchesEmail(' GUEST@example.org '));
        $this->assertFalse($subject->matchesEmail('other@example.org'));
        $this->assertFalse($subject->matchesEmail(null));
        $this->assertFalse($subject->matchesEmail(''));
        $this->assertFalse(PersonalDataSubject::forAccount('9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f')->matchesEmail(''));
    }

    public function test_dumping_it_never_shows_the_address(): void
    {
        $subject = PersonalDataSubject::forEmail('hidden.person@example.org');

        $this->assertStringNotContainsString('hidden.person', print_r($subject, true));
        $this->assertStringNotContainsString('hidden.person', var_export($subject->__debugInfo(), true));
    }

    public function test_it_survives_serialization_for_queued_jobs(): void
    {
        $subject = PersonalDataSubject::forAccount('9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f', 'ana@example.org');

        $copy = unserialize(serialize($subject));

        $this->assertInstanceOf(PersonalDataSubject::class, $copy);
        $this->assertSame($subject->userId(), $copy->userId());
        $this->assertSame($subject->email(), $copy->email());
    }
}
