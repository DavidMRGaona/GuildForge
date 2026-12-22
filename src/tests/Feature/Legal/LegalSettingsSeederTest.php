<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyTemplateInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use App\Infrastructure\Legal\PrivacyPolicyTemplateService;
use Database\Seeders\LegalSettingsSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class LegalSettingsSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Test]
    public function a_fresh_site_is_seeded_with_the_template_and_its_version(): void
    {
        $this->seed(LegalSettingsSeeder::class);
        $settings = $this->app->make(SettingsServiceInterface::class);

        $this->assertSame(PrivacyPolicyTemplate::content(), $settings->getStored('legal_privacy_content'));
        $this->assertSame((string) PrivacyPolicyTemplate::VERSION, $settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
        $this->assertFalse($this->app->make(PrivacyPolicyTemplateInterface::class)->newerTemplateAvailable());
    }

    #[Test]
    public function seeding_never_overwrites_what_a_site_already_has(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_content', '<p>Nuestra política</p>');
        $settings->set('legal_privacy_published', '0');
        $settings->set('legal_terms_content', '<p>Nuestros términos</p>');
        $settings->set('legal_entity_name', 'Asociación Dados');

        $this->seed(LegalSettingsSeeder::class);
        $this->seed(LegalSettingsSeeder::class);

        $this->assertSame('<p>Nuestra política</p>', $settings->getStored('legal_privacy_content'));
        $this->assertSame('0', $settings->getStored('legal_privacy_published'));
        $this->assertSame('<p>Nuestros términos</p>', $settings->getStored('legal_terms_content'));
        $this->assertSame('Asociación Dados', $settings->getStored('legal_entity_name'));
        // The text was not the template's, so no version is claimed for it
        $this->assertNull($settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
        // But the other texts were created
        $this->assertNotNull($settings->getStored('legal_cookies_content'));
    }
}
