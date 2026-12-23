<?php

declare(strict_types=1);

namespace Tests\Feature\Lang;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Translation\Translator;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use Tests\TestCase;

/**
 * Spanish is the fallback language, so a text of a package that has no Spanish one shows its raw key
 * (core#1166).
 */
final class FrameworkTextsInSpanishTest extends TestCase
{
    #[TestWith(['auth'])]
    #[TestWith(['pagination'])]
    #[TestWith(['passwords'])]
    #[TestWith(['validation'])]
    public function test_every_text_of_the_framework_exists_in_spanish(string $file): void
    {
        /** @var array<string, mixed> $texts */
        $texts = require dirname((string) (new ReflectionClass(Translator::class))->getFileName())."/lang/en/{$file}.php";
        // Laravel's own example of a custom message
        unset($texts['custom'], $texts['attributes']);

        $missing = array_filter(
            array_keys(Arr::dot($texts)),
            static fn (string $key): bool => ! Lang::hasForLocale("{$file}.{$key}", 'es'),
        );

        $this->assertSame([], array_values($missing));
    }

    public function test_screen_readers_hear_in_spanish_that_a_field_of_the_panel_is_required(): void
    {
        $this->assertSame('(obligatorio)', __('filament::components/required-mark.label', locale: 'es'));
    }
}
