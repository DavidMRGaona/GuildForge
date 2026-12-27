<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Search\Services\SearchIndexerInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Legal\ReviewedPrivacyPolicy;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * The data a legal page fills in when it is shown, and what depends on them.
 */
final class LegalPageDataTest extends TestCase
{
    use LazilyRefreshDatabase;

    private SettingsServiceInterface $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->settings = $this->app->make(SettingsServiceInterface::class);
    }

    #[Test]
    public function every_legal_search_document_is_refreshed_when_the_periods_change(): void
    {
        $indexer = Mockery::spy(SearchIndexerInterface::class);
        $this->app->instance(SearchIndexerInterface::class, $indexer);

        $this->settings->set('privacy_retention', json_encode(['version' => 1, 'periods' => []], JSON_THROW_ON_ERROR));

        // The labels may sit in any legal text, so every one is refreshed
        foreach (['politica-de-privacidad', 'aviso-legal', 'politica-de-cookies', 'terminos-y-condiciones'] as $slug) {
            $indexer->shouldHaveReceived('refresh')->with('pages', $slug)->once();
        }
    }

    #[Test]
    public function without_a_data_protection_email_the_general_one_answers(): void
    {
        $this->settings->set('legal_privacy_published', '1');
        $this->settings->set('legal_privacy_content', '<p>Escriba a {{email_dpo}}.</p>');
        $this->settings->set('legal_entity_email', 'general@example.test');
        $this->settings->set('legal_entity_dpo_email', '  ');
        $pages = $this->app->make(LegalPageServiceInterface::class);

        $page = $pages->getPublishedPage('politica-de-privacidad');
        $this->assertNotNull($page);
        $this->assertStringContainsString('general@example.test', $page->content);

        $this->settings->set('legal_entity_dpo_email', 'dpd@example.test');
        $page = $pages->getPublishedPage('politica-de-privacidad');
        $this->assertNotNull($page);
        $this->assertStringContainsString('dpd@example.test', $page->content);
    }

    #[Test]
    public function without_any_email_the_contact_phrase_still_reads_well(): void
    {
        $this->settings->set('legal_privacy_published', '1');
        $this->settings->set('legal_privacy_content', '<p>Escriba a {{email_dpo}}.</p>');
        $this->settings->set('legal_entity_email', '');
        $this->settings->set('legal_entity_dpo_email', '');

        $page = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage('politica-de-privacidad');

        $this->assertNotNull($page);
        $this->assertStringContainsString('Escriba a la dirección de contacto de la asociación.', $page->content);
    }

    #[Test]
    public function the_cookie_policy_does_not_say_the_same_address_twice(): void
    {
        $this->settings->set('legal_cookies_published', '1');
        $this->settings->set('legal_cookies_content', '<p>Escriba a {{email}} o {{email_dpo}}.</p>');
        $this->settings->set('legal_entity_email', 'general@example.test');
        $this->settings->set('legal_entity_dpo_email', '');
        $pages = $this->app->make(LegalPageServiceInterface::class);

        $page = $pages->getPublishedPage('politica-de-cookies');
        $this->assertNotNull($page);
        $this->assertStringContainsString('Escriba a general@example.test.', $page->content);

        $this->settings->set('legal_entity_dpo_email', 'dpd@example.test');
        $page = $pages->getPublishedPage('politica-de-cookies');
        $this->assertNotNull($page);
        $this->assertStringContainsString('general@example.test o dpd@example.test', $page->content);
    }

    #[Test]
    public function the_page_shows_the_former_members_clause_without_an_end_when_the_period_is_off(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::FormerMembers));
        $this->settings->set('legal_privacy_published', '1');
        $this->settings->set('legal_privacy_content', ReviewedPrivacyPolicy::content());

        $page = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage('politica-de-privacidad');

        $this->assertNotNull($page);
        $this->assertStringContainsString('Conservación tras dejar de ser socio: la ficha, ya bloqueada, se conserva sin fecha de fin, con los periodos y las cuotas.', $page->content);
        $this->assertStringNotContainsString('Al terminar ese plazo, la ficha se anonimiza', $page->content);
        $this->assertStringNotContainsString('{{', $page->content);
    }

    #[Test]
    public function the_cookie_policy_with_no_address_at_all_uses_the_fallback_phrase(): void
    {
        $this->settings->set('legal_cookies_published', '1');
        $this->settings->set('legal_cookies_content', '<p>Escriba a {{email}} o {{email_dpo}}.</p>');
        $this->settings->set('legal_entity_email', '');
        $this->settings->set('legal_entity_dpo_email', '');
        $pages = $this->app->make(LegalPageServiceInterface::class);

        $page = $pages->getPublishedPage('politica-de-cookies');
        $this->assertNotNull($page);
        $this->assertStringContainsString('Escriba a la dirección de contacto de la asociación.', $page->content);

        $this->settings->set('legal_entity_dpo_email', 'dpd@example.test');
        $page = $pages->getPublishedPage('politica-de-cookies');
        $this->assertNotNull($page);
        $this->assertStringContainsString('Escriba a dpd@example.test.', $page->content);
    }
}
