<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use Database\Seeders\LegalSettingsSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class LegalSettingsSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[Test]
    public function a_fresh_site_has_no_privacy_policy_until_somebody_applies_the_assembled_one(): void
    {
        $this->seed(LegalSettingsSeeder::class);
        // The seeder writes the rows themselves, past the settings cache
        $this->app->make(SettingsServiceInterface::class)->clearCache();
        $policy = $this->app->make(LegalTextStoreInterface::class)->privacyPolicy();

        $this->assertSame(PrivacyPolicyMode::Assembled, $policy->mode);
        $this->assertFalse($policy->chosen);
        $this->assertFalse($policy->hasApplied());
        $this->assertSame(['aviso-legal', 'politica-de-cookies', 'terminos-y-condiciones'], array_keys($this->app->make(LegalPageServiceInterface::class)->getPublishedTitles()));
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
        // But the other texts were created
        $this->assertNotNull($settings->getStored('legal_cookies_content'));
    }
}
