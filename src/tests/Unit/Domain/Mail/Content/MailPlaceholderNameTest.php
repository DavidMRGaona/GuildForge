<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mail\Content;

use App\Domain\Mail\Content\ValueObjects\MailPlaceholderName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailPlaceholderNameTest extends TestCase
{
    public function test_a_name_is_lower_snake_case(): void
    {
        $this->assertSame('renew_url', MailPlaceholderName::tryFrom('renew_url')?->value);
        $this->assertSame('a2', MailPlaceholderName::tryFrom('a2')?->value);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidNames(): array
    {
        return [
            'empty' => [''],
            'starts with a digit' => ['2a'],
            'capital letters' => ['Name'],
            'hyphen' => ['renew-url'],
            'too long' => [str_repeat('a', 41)],
            'marker' => ['{{name}}'],
        ];
    }

    #[DataProvider('invalidNames')]
    public function test_other_names_are_refused(string $name): void
    {
        $this->assertNull(MailPlaceholderName::tryFrom($name));
    }

    public function test_names_in_finds_markers_with_spaces(): void
    {
        $this->assertSame(['name', 'site'], MailPlaceholderName::namesIn('Hola {{ name }} y {{site}}, {{name}}'));
    }

    public function test_names_in_ignores_what_is_not_a_marker(): void
    {
        $this->assertSame([], MailPlaceholderName::namesIn('Hora: 18:00, {name}, {{ Name }}, {{2x}}'));
    }
}
