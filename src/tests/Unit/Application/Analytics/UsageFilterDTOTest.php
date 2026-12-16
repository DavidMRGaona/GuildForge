<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Analytics;

use App\Application\Analytics\DTOs\UsageFilterDTO;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UsageFilterDTOTest extends TestCase
{
    public function test_a_closed_filter_keeps_its_values(): void
    {
        $filter = UsageFilterDTO::closed('system', 'Tables/Index', ['dnd5e', 'call-of-cthulhu']);

        $this->assertSame('system', $filter->key);
        $this->assertSame('Tables/Index', $filter->page);
        $this->assertSame(['dnd5e', 'call-of-cthulhu'], $filter->values);
    }

    public function test_an_open_filter_has_no_values(): void
    {
        $this->assertNull(UsageFilterDTO::open('text', 'Tables/Index')->values);
    }

    public function test_a_filter_can_read_its_values_from_data(): void
    {
        $filter = UsageFilterDTO::fromData('tag', 'Events/Index', static fn (): array => ['a']);

        $this->assertInstanceOf(\Closure::class, $filter->values);
    }

    #[DataProvider('invalidKeys')]
    public function test_a_key_must_be_lower_snake_case(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        UsageFilterDTO::open($key, 'Events/Index');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidKeys(): array
    {
        return [
            'empty' => [''],
            'upper case' => ['Tag'],
            'dash' => ['only-mine'],
            'starts with a digit' => ['1tag'],
            'too long' => [str_repeat('a', 41)],
        ];
    }

    #[DataProvider('invalidPages')]
    public function test_a_page_must_be_a_component_name(string $page): void
    {
        $this->expectException(InvalidArgumentException::class);

        UsageFilterDTO::open('tag', $page);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPages(): array
    {
        return [
            'empty' => [''],
            'a url with a query' => ['/eventos?tags=a'],
            'spaces' => ['Events Index'],
            'too long' => [str_repeat('a', 121)],
        ];
    }

    /**
     * @param  list<mixed>  $values
     */
    #[DataProvider('invalidValues')]
    public function test_a_closed_list_only_holds_short_plain_values(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);

        UsageFilterDTO::closed('tag', 'Events/Index', $values);
    }

    /**
     * @return array<string, array{list<mixed>}>
     */
    public static function invalidValues(): array
    {
        return [
            'upper case' => [['Rol']],
            'an email' => [['ana@example.org']],
            'a space' => [['role playing']],
            'the reserved set' => [['set']],
            'the reserved none' => [['none']],
            'not a string' => [[12]],
            'null' => [[null]],
            'too long' => [[str_repeat('a', 51)]],
            'too many' => [array_map(static fn (int $n): string => 'v'.$n, range(1, 201))],
        ];
    }
}
