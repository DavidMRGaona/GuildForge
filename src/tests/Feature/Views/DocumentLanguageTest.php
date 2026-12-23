<?php

declare(strict_types=1);

namespace Tests\Feature\Views;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The browser takes the site's language from <html lang> (resources/js/utils/siteLocale.ts, core#1101).
 */
final class DocumentLanguageTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[DataProvider('locales')]
    public function test_the_page_declares_the_applications_language(string $locale, string $lang): void
    {
        $this->app->setLocale($locale);

        $this->get('/')
            ->assertOk()
            ->assertSee('<html lang="'.$lang.'">', false);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function locales(): array
    {
        return [
            'Spanish' => ['es', 'es'],
            'English' => ['en', 'en'],
            'British English' => ['en_GB', 'en-GB'],
        ];
    }
}
