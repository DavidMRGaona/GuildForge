<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Database\Seeders\LegalSettingsSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * What «Páginas legales» offers a site that has saved nothing (core#1307): the same texts the seeder writes,
 * never a copy of its own.
 */
final class LegalPagesDefaultTextsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_form_offers_the_texts_the_seeder_writes(): void
    {
        /** @var array<string, string> $offered */
        $offered = (new ReflectionMethod(LegalPagesSettings::class, 'getDefaultSettings'))->invoke(new LegalPagesSettings);

        $this->seed(LegalSettingsSeeder::class);
        $seeded = SettingModel::query()->whereIn('key', array_keys($offered))->pluck('value', 'key')->all();

        // Neither writes a privacy policy: a site without one starts in the assembled mode (core#1286)
        $this->assertSame('', $offered[PrivacyPolicyKeys::OWN_TEXT]);
        unset($offered[PrivacyPolicyKeys::OWN_TEXT], $offered[PrivacyPolicyKeys::PUBLISHED]);
        $this->assertCount(count($offered), $seeded);

        foreach ($offered as $key => $value) {
            // The panel offers every page unpublished
            if (! str_ends_with($key, '_published')) {
                $this->assertSame($seeded[$key], $value, $key);
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function pages(): array
    {
        return [
            'legal notice' => ['aviso-legal', 'legal_notice_published'],
            'cookies' => ['politica-de-cookies', 'legal_cookies_published'],
            'terms' => ['terminos-y-condiciones', 'legal_terms_published'],
        ];
    }

    #[DataProvider('pages')]
    public function test_publishing_the_offered_text_as_it_is_shows_the_template(string $slug, string $published): void
    {
        $this->seed(LegalSettingsSeeder::class);
        $this->app->make(SettingsServiceInterface::class)->clearCache();
        $expected = $this->words($slug);

        SettingModel::query()->where('key', 'like', 'legal_%')->delete();
        $this->app->make(SettingsServiceInterface::class)->clearCache();
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(LegalPagesSettings::class)
            ->fillForm([$published => true])
            ->call('save')
            ->assertHasNoFormErrors();

        // The labels, tables included, survive the editor
        $this->assertSame($expected, $this->words($slug));
    }

    private function words(string $slug): string
    {
        $page = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage($slug);
        $this->assertNotNull($page);
        $this->assertStringNotContainsString('{{', $page->content);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $page->content)))));
    }
}
