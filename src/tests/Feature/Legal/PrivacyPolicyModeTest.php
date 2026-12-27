<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\PolicyAssemblyRunnerInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Search\Sources\PageSearchSource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Legal\InProcessPolicyAssemblyRunner;
use Tests\TestCase;

/**
 * What the public page, the search and the daily review read of the privacy policy in each mode (core#1286).
 */
final class PrivacyPolicyModeTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Reading never puts the policy together: whatever asks for it here breaks the test
        $this->app->instance(PolicyAssemblyRunnerInterface::class, new InProcessPolicyAssemblyRunner(static fn () => throw new RuntimeException('Assembled while reading')));
    }

    private function set(string $key, string $value): void
    {
        $this->app->make(SettingsServiceInterface::class)->set($key, $value);
    }

    private function url(): string
    {
        return route('legal.show', PrivacyPolicyKeys::SLUG);
    }

    public function test_a_site_with_a_stored_text_shows_it_to_the_letter_and_so_does_the_search(): void
    {
        $this->set('legal_entity_name', 'Asociación Dados');
        $this->set(PrivacyPolicyKeys::OWN_TEXT, "<h2>Quiénes somos</h2>\r\n<p>Somos <strong>{{nombre}}</strong>  y guardamos los datos {{plazo_baja}}.</p>");
        $this->set(PrivacyPolicyKeys::PUBLISHED, '1');

        $shown = "<h2>Quiénes somos</h2>\n<p>Somos <strong>Asociación Dados</strong>  y guardamos los datos 14 días.</p>";
        $page = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage(PrivacyPolicyKeys::SLUG);

        $this->assertNotNull($page);
        $this->assertSame($shown, str_replace("\r\n", "\n", $page->content));
        $this->assertNull($page->language, 'The site does not say the language of a text it did not write');
        $this->assertSame('Quiénes somos Somos Asociación Dados y guardamos los datos 14 días.', $this->app->make(PageSearchSource::class)->document(PrivacyPolicyKeys::SLUG)?->body);
        $this->get($this->url())->assertOk()->assertInertia(static fn (AssertableInertia $props): AssertableInertia => $props
            ->component('Legal/Show')
            ->where('content', $page->content)
            ->where('language', null)
            ->etc());
    }

    public function test_a_site_with_no_text_is_in_the_assembled_mode_with_nothing_published(): void
    {
        // Even with the switch on, as a site that never wrote anything could have it
        $this->set(PrivacyPolicyKeys::PUBLISHED, '1');
        $this->set(PrivacyPolicyKeys::ADDENDUM, '<p>Solo el apartado</p>');
        $legal = $this->app->make(LegalPageServiceInterface::class);

        $this->assertSame(PrivacyPolicyMode::Assembled, $this->app->make(LegalTextStoreInterface::class)->privacyPolicy()->mode);
        $this->assertNull($legal->getPublishedPage(PrivacyPolicyKeys::SLUG));
        $this->assertArrayNotHasKey(PrivacyPolicyKeys::SLUG, $legal->getPublishedTitles());
        $this->assertNull($this->app->make(PageSearchSource::class)->document(PrivacyPolicyKeys::SLUG));
        $this->get($this->url())->assertNotFound();
    }

    public function test_the_assembled_mode_shows_what_was_applied_with_the_section_of_the_association_at_the_end(): void
    {
        $this->set(PrivacyPolicyKeys::OWN_TEXT, '<p>Mi texto</p>');
        $this->set(PrivacyPolicyKeys::MODE, 'assembled');
        $this->set(PrivacyPolicyKeys::APPLIED_TEXT, "<h2>1. Montada</h2>\n<p>{{plazo_baja}}</p>\n");
        $this->set(PrivacyPolicyKeys::ADDENDUM, '<p>De la asociación</p>');
        $this->set(PrivacyPolicyKeys::PUBLISHED, '1');

        $this->get($this->url())->assertOk()->assertInertia(static fn (AssertableInertia $props): AssertableInertia => $props
            ->where('content', "<h2>1. Montada</h2>\n<p>14 días</p>\n\n<p>De la asociación</p>")
            ->where('language', 'es')
            ->etc());
        $this->assertStringContainsString('De la asociación', (string) $this->app->make(PageSearchSource::class)->document(PrivacyPolicyKeys::SLUG)?->body);

        // Back to the own text, which was kept
        $this->set(PrivacyPolicyKeys::MODE, 'own');
        $this->get($this->url())->assertInertia(static fn (AssertableInertia $props): AssertableInertia => $props->where('content', '<p>Mi texto</p>')->where('language', null)->etc());
    }

    public function test_an_assembled_policy_is_whole_in_spanish_on_a_site_in_another_language(): void
    {
        $this->app->setLocale('en');
        $this->set(PrivacyPolicyKeys::MODE, 'assembled');
        $this->set(PrivacyPolicyKeys::APPLIED_TEXT, '<p>Se guarda {{plazo_baja}}. Escriba a {{email}}.</p>');
        $this->set(PrivacyPolicyKeys::PUBLISHED, '1');

        $page = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage(PrivacyPolicyKeys::SLUG);

        $this->assertSame('<p>Se guarda 14 días. Escriba a la dirección de contacto de la asociación.</p>', $page?->content);
        $this->assertSame('Privacy policy', $page->title, 'The title is the site\'s');
        $this->assertSame('en', $this->app->getLocale(), 'The language of the request is put back');
    }

    /**
     * @return array<string, array{?string, string, PrivacyPolicyMode}>
     */
    public static function modes(): array
    {
        return [
            'nothing chosen, with a text' => [null, '<p>Texto</p>', PrivacyPolicyMode::Own],
            'nothing chosen, no text' => [null, '', PrivacyPolicyMode::Assembled],
            'nothing chosen, the empty paragraph the editor leaves' => ['', '<p></p>', PrivacyPolicyMode::Assembled],
            'a value this version does not know' => ['someday', '<p>Texto</p>', PrivacyPolicyMode::Own],
            'chosen own, no text' => ['own', '', PrivacyPolicyMode::Own],
            'chosen assembled, with a text' => ['assembled', '<p>Texto</p>', PrivacyPolicyMode::Assembled],
        ];
    }

    #[DataProvider('modes')]
    public function test_the_mode_a_site_is_in(?string $stored, string $own, PrivacyPolicyMode $expected): void
    {
        $this->assertSame($expected, PrivacyPolicyMode::of($stored, $own));
    }

    public function test_the_daily_review_keeps_what_the_mode_shows_and_says_whose_text_it_is(): void
    {
        $this->set(PrivacyPolicyKeys::OWN_TEXT, '<p>Mi texto</p>');
        $versions = $this->app->make(LegalPageVersionsInterface::class);
        $versions->reviewCurrent(PrivacyPolicyKeys::SLUG);

        $this->set(PrivacyPolicyKeys::MODE, 'assembled');
        $this->set(PrivacyPolicyKeys::APPLIED_TEXT, '<p>Montada</p>');
        $this->assertTrue($versions->reviewCurrent(PrivacyPolicyKeys::SLUG));
        $this->assertFalse($versions->reviewCurrent(PrivacyPolicyKeys::SLUG));

        $this->assertSame(
            [['own', '<p>Mi texto</p>'], ['assembled', '<p>Montada</p>']],
            LegalPageVersionModel::query()->orderBy('created_at')->orderBy('id')->get()->map(static fn (LegalPageVersionModel $row): array => [$row->kind, $row->rendered])->all(),
        );
    }
}
