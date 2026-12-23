<?php

declare(strict_types=1);

namespace Tests\Unit\Lang;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every server text exists in Spanish and in English, takes the same placeholders and has the same
 * plural variants (core#1166): a key missing from one shows another language or its raw name.
 *
 * lang/es.json has no English file on purpose: its keys already are the English texts of the framework.
 */
final class TranslationParityTest extends TestCase
{
    private const string LANG_PATH = __DIR__.'/../../../lang';

    #[DataProvider('files')]
    public function test_every_key_exists_in_both_languages(string $file): void
    {
        $spanish = array_keys($this->texts('es', $file));
        $english = array_keys($this->texts('en', $file));

        $this->assertSame([], array_values(array_diff($spanish, $english)), "Missing in lang/en/{$file}");
        $this->assertSame([], array_values(array_diff($english, $spanish)), "Missing in lang/es/{$file}");
    }

    #[DataProvider('files')]
    public function test_every_text_takes_the_same_placeholders_in_both_languages(string $file): void
    {
        $this->assertSame([], $this->differences($file, $this->placeholders(...)), "Placeholders of {$file} (es, en)");
    }

    #[DataProvider('files')]
    public function test_every_text_has_the_same_plural_variants_in_both_languages(string $file): void
    {
        $this->assertSame([], $this->differences($file, $this->pluralVariants(...)), "Plural variants of {$file} (es, en)");
    }

    /**
     * @return array<string, array{string}>
     */
    public static function files(): array
    {
        $files = [];

        foreach (['es', 'en'] as $locale) {
            foreach (glob(self::LANG_PATH."/{$locale}/*.php") ?: [] as $path) {
                $files[basename($path)] = [basename($path)];
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * The keys in both languages whose texts do not match, with what each language has.
     *
     * @param  callable(string): list<string>  $read
     * @return array<string, array{es: list<string>, en: list<string>}>
     */
    private function differences(string $file, callable $read): array
    {
        $english = $this->texts('en', $file);
        $differences = [];

        foreach (array_intersect_key($this->texts('es', $file), $english) as $key => $text) {
            $es = $read($text);
            $en = $read($english[$key]);

            if ($es !== $en) {
                $differences[$key] = ['es' => $es, 'en' => $en];
            }
        }

        return $differences;
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $text): array
    {
        preg_match_all('/:([a-z_]+)/i', $text, $matches);

        $names = array_unique(array_map(strtolower(...), $matches[1]));
        sort($names);

        return $names;
    }

    /**
     * The condition of each variant ({1}, [2,*]), empty for those without one.
     *
     * @return list<string>
     */
    private function pluralVariants(string $text): array
    {
        return array_map(
            // Only digits, commas and asterisks: the "[Test]" of a mail subject is not a condition
            static fn (string $variant): string => preg_match('/^[{\[][\d,*]+[}\]]/', $variant, $matches) === 1 ? $matches[0] : '',
            explode('|', $text),
        );
    }

    /**
     * @return array<string, string>
     */
    private function texts(string $locale, string $file): array
    {
        $path = self::LANG_PATH."/{$locale}/{$file}";

        return is_file($path) ? Arr::dot(require $path) : [];
    }
}
