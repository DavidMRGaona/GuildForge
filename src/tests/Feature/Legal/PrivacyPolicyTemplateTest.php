<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyTemplateInterface;
use App\Application\Search\Services\SearchIndexerInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Legal\Enums\TemplateDiffOutcome;
use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use App\Infrastructure\Legal\PrivacyPolicyTemplateService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PrivacyPolicyTemplateTest extends TestCase
{
    use LazilyRefreshDatabase;

    private SettingsServiceInterface $settings;

    private PrivacyPolicyTemplateInterface $template;

    protected function setUp(): void
    {
        parent::setUp();

        $this->settings = $this->app->make(SettingsServiceInterface::class);
        $this->template = $this->app->make(PrivacyPolicyTemplateInterface::class);
    }

    #[Test]
    public function the_template_asks_for_no_id_card_and_says_the_decided_sentence(): void
    {
        $content = $this->template->content();

        $this->assertStringNotContainsString('copia de su DNI', $content);
        $this->assertStringContainsString('Si tenemos dudas razonables sobre su identidad, podremos pedirle información adicional para confirmarla', $content);
        $this->assertStringContainsString('«Descargar mis datos»', $content);
        $this->assertStringContainsString('«Darme de baja»', $content);
        $this->assertStringContainsString('art. 32 LOPDGDD', $content);
        $this->assertStringNotContainsString('5 años tras la baja', $content);
    }

    #[Test]
    public function the_template_uses_every_label_and_none_of_the_old_fixed_periods(): void
    {
        $content = $this->template->content();

        foreach (RetentionLabel::tokens() as $token) {
            $this->assertStringContainsString($token, $content);
        }

        $this->assertStringNotContainsString('2 años tras la última actividad', $content);
    }

    #[Test]
    public function nothing_is_offered_when_the_site_saved_no_text(): void
    {
        $this->assertFalse($this->template->newerTemplateAvailable());
    }

    #[Test]
    public function a_text_saved_before_there_were_versions_is_offered_the_newer_template(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Mi política</p>');

        $this->assertTrue($this->template->newerTemplateAvailable());
    }

    #[Test]
    public function a_text_based_on_the_current_version_is_not_offered_anything(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Mi política</p>');
        $this->settings->set(PrivacyPolicyTemplateService::VERSION_KEY, (string) PrivacyPolicyTemplate::VERSION);

        $this->assertFalse($this->template->newerTemplateAvailable());
    }

    #[Test]
    public function an_older_version_is_offered_the_current_one(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Mi política</p>');
        $this->settings->set(PrivacyPolicyTemplateService::VERSION_KEY, (string) (PrivacyPolicyTemplate::VERSION - 1));

        $this->assertTrue($this->template->newerTemplateAvailable());
    }

    #[Test]
    public function keeping_the_text_dismisses_this_version_without_touching_the_text(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Mi política</p>');

        $this->template->dismissCurrentVersion();

        $this->assertFalse($this->template->newerTemplateAvailable());
        $this->assertSame('<p>Mi política</p>', $this->settings->getStored('legal_privacy_content'));
        $this->assertNull($this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
    }

    #[Test]
    public function the_very_same_text_is_never_offered(): void
    {
        $this->settings->set('legal_privacy_content', $this->template->content());

        $this->assertFalse($this->template->newerTemplateAvailable());
    }

    #[Test]
    public function an_unreadable_version_counts_as_no_version(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Mi política</p>');
        $this->settings->set(PrivacyPolicyTemplateService::DISMISSED_KEY, 'no es un número');

        // Read as no version at all: offered, not an error
        $this->assertTrue($this->template->newerTemplateAvailable());
    }

    #[Test]
    public function the_diff_lists_what_only_the_saved_text_and_only_the_template_have(): void
    {
        $this->settings->set('legal_privacy_content', '<h2>1. Normativa aplicable</h2><p>Acompañando copia de su DNI.</p>');

        $diff = $this->template->diffWithSavedText();

        $this->assertSame(TemplateDiffOutcome::Differences, $diff->outcome);
        $this->assertContains(['type' => 'removed', 'text' => 'Acompañando copia de su DNI.'], $diff->lines);
        $this->assertNotEmpty(array_filter($diff->lines, static fn (array $line): bool => $line['type'] === 'added'));
    }

    #[Test]
    public function only_formatting_or_links_changing_is_said_instead_of_an_empty_diff(): void
    {
        $service = $this->template;

        $withLinks = str_replace('<em>/perfil</em>', '<a href="https://example.test/perfil">/perfil</a>', $service->content());
        $this->settings->set('legal_privacy_content', $withLinks);
        $this->assertSame(TemplateDiffOutcome::FormattingOnly, $service->diffWithSavedText()->outcome);
    }

    #[Test]
    public function a_very_long_text_is_not_compared(): void
    {
        $this->settings->set('legal_privacy_content', str_repeat('<p>línea</p>', PrivacyPolicyTemplateService::MAX_LINES + 1));
        $this->assertSame(TemplateDiffOutcome::TooLong, $this->template->diffWithSavedText()->outcome);

        $this->settings->set('legal_privacy_content', str_repeat('x', PrivacyPolicyTemplateService::MAX_BYTES + 1));
        $this->assertSame(TemplateDiffOutcome::TooLong, $this->template->diffWithSavedText()->outcome);
    }

    #[Test]
    public function with_no_saved_text_there_is_nothing_to_compare(): void
    {
        $this->assertSame(TemplateDiffOutcome::NoSavedText, $this->template->diffWithSavedText()->outcome);
    }

    #[Test]
    public function the_template_is_never_written_to_the_saved_text_by_anything_here(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Mi política</p>');

        $this->template->newerTemplateAvailable();
        $this->template->diffWithSavedText();
        $this->template->dismissCurrentVersion();
        $this->template->markCurrentVersionApplied();

        $this->assertSame('<p>Mi política</p>', $this->settings->getStored('legal_privacy_content'));
    }

    #[Test]
    public function the_privacy_search_document_is_refreshed_when_the_periods_change(): void
    {
        $indexer = Mockery::spy(SearchIndexerInterface::class);
        $this->app->instance(SearchIndexerInterface::class, $indexer);

        $this->settings->set('privacy_retention', json_encode(['version' => 1, 'periods' => []], JSON_THROW_ON_ERROR));

        $indexer->shouldHaveReceived('refresh')->with('pages', 'politica-de-privacidad')->once();
    }
}
