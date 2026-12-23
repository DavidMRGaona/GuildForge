<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Authorization\ValueObjects;

use App\Domain\Authorization\ValueObjects\AgeBands;
use App\Domain\Authorization\ValueObjects\MembershipDay;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AgeBandsTest extends TestCase
{
    public function test_the_bands_cover_every_age_without_gaps_or_overlaps(): void
    {
        $this->assertSame(
            [['from' => 0, 'to' => 13], ['from' => 14, 'to' => 30], ['from' => 31, 'to' => null]],
            AgeBands::startingAt(0, 14, 31)->ranges(),
        );
    }

    #[DataProvider('births')]
    public function test_a_person_falls_in_the_band_of_their_age_that_day(?string $bornOn, string $on, ?int $band): void
    {
        $this->assertSame($band, AgeBands::startingAt(0, 14, 31)->indexOf(
            $bornOn === null ? null : MembershipDay::fromString($bornOn),
            MembershipDay::fromString($on),
        ));
    }

    /**
     * @return array<string, array{string|null, string, int|null}>
     */
    public static function births(): array
    {
        return [
            'the day before turning 14' => ['2012-06-10', '2026-06-09', 0],
            'the day of turning 14' => ['2012-06-10', '2026-06-10', 1],
            'still 30' => ['1995-06-10', '2026-06-09', 1],
            'already 31' => ['1995-06-10', '2026-06-10', 2],
            'born on 29 February, 28 February of a common year' => ['2012-02-29', '2026-02-28', 0],
            'born on 29 February, 1 March of a common year' => ['2012-02-29', '2026-03-01', 1],
            'born that day' => ['2026-06-10', '2026-06-10', 0],
            'no date of birth' => [null, '2026-06-10', null],
            'born later: not a date of birth' => ['2026-06-11', '2026-06-10', null],
            'older than anybody: not a date of birth' => ['0001-01-01', '2026-06-10', null],
        ];
    }

    /**
     * @param  list<int>  $starts
     */
    #[DataProvider('notBands')]
    public function test_other_starts_are_refused(array $starts): void
    {
        $this->expectException(InvalidArgumentException::class);

        AgeBands::startingAt(...$starts);
    }

    /**
     * @return array<string, array{list<int>}>
     */
    public static function notBands(): array
    {
        return [
            'none' => [[]],
            'ages left out below' => [[14, 31]],
            'out of order' => [[0, 31, 14]],
            'repeated' => [[0, 14, 14]],
            'past any age' => [[0, 131]],
            'too many: they would tell the ages one by one' => [range(0, AgeBands::MAX_BANDS)],
        ];
    }
}
