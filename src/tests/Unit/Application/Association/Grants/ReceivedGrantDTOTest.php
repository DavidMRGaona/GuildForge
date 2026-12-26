<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Association\Grants;

use App\Application\Association\Grants\DTOs\ReceivedGrantDTO;
use App\Domain\Association\Grants\Exceptions\InvalidReceivedGrantException;
use App\Domain\Association\Grants\ReceivedGrantRule;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReceivedGrantDTOTest extends TestCase
{
    public function test_it_keeps_what_it_is_given(): void
    {
        $grant = $this->grant(purpose: 'Premios del torneo juvenil', received: 200_000, returned: 5_000);

        $this->assertSame('grant-1', $grant->id);
        $this->assertSame('Ayuntamiento', $grant->grantor);
        $this->assertSame('Ayudas a asociaciones 2027', $grant->reference);
        $this->assertSame('Premios del torneo juvenil', $grant->purpose);
        $this->assertSame('2027-03-15', $grant->awardedOn);
        $this->assertSame([300_000, 200_000, 5_000], [$grant->awardedCents, $grant->receivedCents, $grant->returnedCents]);
    }

    public function test_a_uuid_is_kept_in_lower_case(): void
    {
        $this->assertSame('0193c1f0-0000-7000-8000-00000000abcd', $this->grant(id: '0193C1F0-0000-7000-8000-00000000ABCD')->id);
    }

    public function test_its_texts_are_one_clean_line_cut_to_their_maximum(): void
    {
        $grant = $this->grant(
            grantor: "  Área de\n Juventud\u{202E} ",
            reference: str_repeat('a', ReceivedGrantDTO::REFERENCE_MAX_LENGTH + 1),
            purpose: "Premios\r\n\r\ny carteles",
        );

        $this->assertSame('Área de Juventud', $grant->grantor);
        $this->assertSame(str_repeat('a', ReceivedGrantDTO::REFERENCE_MAX_LENGTH - 1).'…', $grant->reference);
        $this->assertSame('Premios y carteles', $grant->purpose);
    }

    public function test_a_blank_purpose_is_none(): void
    {
        $this->assertNull($this->grant(purpose: " \u{200B}\n")->purpose);
    }

    /**
     * What was returned or received may be above what was awarded: it is told as the books have it
     */
    public function test_the_amounts_are_not_compared_with_one_another(): void
    {
        $grant = $this->grant(received: 300_001, returned: 300_002);

        $this->assertSame([300_001, 300_002], [$grant->receivedCents, $grant->returnedCents]);
    }

    /**
     * @param  Closure(self): ReceivedGrantDTO  $build
     */
    #[DataProvider('brokenGrants')]
    public function test_it_refuses_what_breaks_the_contract(Closure $build, ReceivedGrantRule $rule, ?string $grantId = 'grant-1'): void
    {
        try {
            $build($this);
        } catch (InvalidReceivedGrantException $exception) {
            $this->assertSame($rule, $exception->rule);
            $this->assertSame($grantId, $exception->grantId);
            $this->assertStringNotContainsString('Ayuda', $exception->getMessage());

            return;
        }

        $this->fail('The grant should have been refused.');
    }

    /**
     * @return iterable<string, array{0: Closure(self): ReceivedGrantDTO, 1: ReceivedGrantRule, 2?: null}>
     */
    public static function brokenGrants(): iterable
    {
        yield 'an id that is a title' => [static fn (self $test): ReceivedGrantDTO => $test->grant(id: 'Ayuda 1'), ReceivedGrantRule::UnstableId, null];
        yield 'nobody gives it' => [static fn (self $test): ReceivedGrantDTO => $test->grant(grantor: " \u{200B}"), ReceivedGrantRule::BlankGrantor];
        yield 'text that is not UTF-8' => [static fn (self $test): ReceivedGrantDTO => $test->grant(grantor: "\xC3\x28"), ReceivedGrantRule::BlankGrantor];
        yield 'no call' => [static fn (self $test): ReceivedGrantDTO => $test->grant(reference: ''), ReceivedGrantRule::BlankReference];
        yield 'a day that does not exist' => [static fn (self $test): ReceivedGrantDTO => $test->grant(awardedOn: '2027-02-30'), ReceivedGrantRule::InvalidDay];
        yield 'an instant' => [static fn (self $test): ReceivedGrantDTO => $test->grant(awardedOn: '2027-02-20 10:00'), ReceivedGrantRule::InvalidDay];
        yield 'nothing awarded' => [static fn (self $test): ReceivedGrantDTO => $test->grant(awarded: 0), ReceivedGrantRule::NothingAwarded];
        yield 'less than nothing received' => [static fn (self $test): ReceivedGrantDTO => $test->grant(received: -1), ReceivedGrantRule::NegativeAmount];
        yield 'less than nothing returned' => [static fn (self $test): ReceivedGrantDTO => $test->grant(returned: -1), ReceivedGrantRule::NegativeAmount];
    }

    private function grant(
        string $id = 'grant-1',
        string $grantor = 'Ayuntamiento',
        string $reference = 'Ayudas a asociaciones 2027',
        ?string $purpose = null,
        string $awardedOn = '2027-03-15',
        int $awarded = 300_000,
        int $received = 0,
        int $returned = 0,
    ): ReceivedGrantDTO {
        return new ReceivedGrantDTO($id, $grantor, $reference, $purpose, $awardedOn, $awarded, $received, $returned);
    }
}
