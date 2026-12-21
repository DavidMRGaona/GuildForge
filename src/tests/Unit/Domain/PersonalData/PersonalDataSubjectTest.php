<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use InvalidArgumentException;
use LogicException;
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
        yield 'nothing before the at' => ['@example.org'];
        yield 'nothing after the at' => ['guest@'];
        yield 'control character' => ["guest@example.org\n".'bcc@example.org'];
    }

    /**
     * Whatever registration, the profile or the panel accept (Laravel's `email` rule) must be
     * usable, or such an account could never be anonymized.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function addressesLaravelAccepts(): iterable
    {
        yield 'international domain' => ['Ana@España.es', 'ana@españa.es'];
        yield 'no dot in the domain' => ['ana@localhost', 'ana@localhost'];
        yield 'quoted local part' => ['"ana lopez"@example.org', '"ana lopez"@example.org'];
        yield 'plus' => ['ana+mesas@example.org', 'ana+mesas@example.org'];
    }

    #[DataProvider('addressesLaravelAccepts')]
    public function test_any_address_laravel_accepts_is_a_subject(string $email, string $normalised): void
    {
        $this->assertSame($normalised, PersonalDataSubject::forEmail($email)->email());
        $this->assertSame($normalised, PersonalDataSubject::forAccount('9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f', $email)->email());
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

    public function test_it_refuses_to_be_serialized_so_the_address_never_reaches_a_queue_in_clear(): void
    {
        $subject = PersonalDataSubject::forAccount('9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f', 'hidden.person@example.org');

        try {
            serialize($subject);
            $this->fail('A subject must not be serialized: its address would be stored in clear.');
        } catch (LogicException $exception) {
            $this->assertStringNotContainsString('hidden.person', $exception->getMessage());
        }
    }
}
