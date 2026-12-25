<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Legal\Templates\CookiePolicyTemplate;
use App\Infrastructure\Legal\Templates\LegalNoticeTemplate;
use App\Infrastructure\Legal\Templates\TermsTemplate;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The cookie policy, the terms and the legal notice the site offers (core#1307).
 */
final class LegalTemplatesTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var array<string, string> */
    private const array ENTITY = [
        'legal_entity_name' => 'Asociación Dados',
        'legal_entity_cif' => 'G12345678',
        'legal_entity_address' => 'Calle Mayor, 1',
        'legal_entity_email' => 'hola@example.org',
        'legal_entity_phone' => '600 000 000',
        'legal_entity_dpo_email' => '',
        'legal_entity_registry' => 'Registro de Asociaciones, número 7',
        'legal_entity_domain' => 'dados.example.org',
    ];

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function templates(): array
    {
        return [
            'legal notice' => ['aviso-legal', 'legal_notice_', LegalNoticeTemplate::content()],
            'cookies' => ['politica-de-cookies', 'legal_cookies_', CookiePolicyTemplate::content()],
            'terms' => ['terminos-y-condiciones', 'legal_terms_', TermsTemplate::content()],
        ];
    }

    #[Test]
    #[DataProvider('templates')]
    public function every_label_is_filled_in_and_the_text_follows_the_style(string $slug, string $prefix, string $template): void
    {
        $page = $this->page($slug, $prefix, $template);

        $this->assertStringNotContainsString('{{', $page);
        $this->assertStringNotContainsString('}}', $page);
        $this->assertDoesNotMatchRegularExpression('/[«»“”—–]/u', $template);
        $this->assertStringNotContainsString(';', html_entity_decode($template));
        $this->assertDoesNotMatchRegularExpression('/<(p|li|td)>\s*<\/\1>/', $page);
    }

    #[Test]
    #[DataProvider('templates')]
    public function a_datum_nobody_filled_in_leaves_no_trace(string $slug, string $prefix, string $template): void
    {
        $page = $this->page($slug, $prefix, $template, ['legal_entity_phone' => '', 'legal_entity_registry' => ' ', 'legal_entity_address' => '']);

        $this->assertStringNotContainsString('Teléfono:', $page);
        $this->assertStringNotContainsString('Datos registrales:', $page);
        $this->assertStringNotContainsString('Domicilio social:', $page);

        if ($slug !== 'politica-de-cookies') {
            $this->assertStringContainsString('CIF/NIF: G12345678', $page);
            $this->assertStringContainsString('Correo electrónico: hola@example.org</p>', $page);
        }
    }

    #[Test]
    #[DataProvider('templates')]
    public function without_an_address_the_sentences_still_read_well(string $slug, string $prefix, string $template): void
    {
        $page = $this->page($slug, $prefix, $template, ['legal_entity_email' => '']);

        $this->assertStringNotContainsString('Correo electrónico:', $page);
        $this->assertDoesNotMatchRegularExpression('/escrib[ai]r? a[ ,.]*(?:\.|,)/u', $page);
    }

    #[Test]
    public function the_privacy_policy_loses_its_empty_lines_too(): void
    {
        $page = $this->page('politica-de-privacidad', 'legal_privacy_', "<p><strong>{{nombre}}</strong><br>\nCorreo electrónico: {{email}}<br>\nTeléfono: {{telefono}}</p>", ['legal_entity_phone' => '']);

        $this->assertStringContainsString('hola@example.org</p>', $page);
        $this->assertStringNotContainsString('Teléfono', $page);
    }

    #[Test]
    public function the_older_terms_keep_the_line_with_the_datum_that_is_left(): void
    {
        $page = $this->page('terminos-y-condiciones', 'legal_terms_', "<p>Datos de contacto: {{email}} | {{telefono}}<br>\nDatos registrales: {{registro}}</p>", ['legal_entity_phone' => '', 'legal_entity_registry' => '']);

        $this->assertSame('<p>Datos de contacto: hola@example.org</p>', $page);
    }

    #[Test]
    public function the_privacy_and_cookie_policies_are_never_accepted_by_using_the_site(): void
    {
        $terms = strip_tags(TermsTemplate::content());

        $this->assertStringContainsString('La política de privacidad y la política de cookies no se aceptan por usar el sitio', $terms);
        $this->assertStringNotContainsString('conocimiento y aceptación', $terms);
    }

    #[Test]
    public function the_legal_notice_and_the_terms_say_the_same_about_accepting_and_about_what_people_publish(): void
    {
        $notice = strip_tags(LegalNoticeTemplate::content());

        $this->assertStringNotContainsString('sin reservas', $notice);
        $this->assertStringContainsString('Lo que publican las personas que usan el sitio se rige por los términos y condiciones.', $notice);
    }

    /**
     * @param  array<string, string>  $entity
     */
    private function page(string $slug, string $prefix, string $content, array $entity = []): string
    {
        $settings = $this->app->make(SettingsServiceInterface::class);

        foreach ([...self::ENTITY, ...$entity, $prefix.'published' => '1', $prefix.'content' => $content] as $key => $value) {
            $settings->set($key, $value);
        }

        return $this->app->make(LegalPageServiceInterface::class)->getPublishedPage($slug)->content ?? '';
    }
}
