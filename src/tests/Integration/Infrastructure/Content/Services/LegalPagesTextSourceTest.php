<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Content\Services;

use App\Application\Content\DTOs\EditorTextDTO;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Content\Sources\LegalPagesTextSource;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class LegalPagesTextSourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_reads_and_rewrites_the_section_of_the_association_apart_from_the_own_text(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set(PrivacyPolicyKeys::OWN_TEXT, '<p>Propio</p>');
        $settings->set(PrivacyPolicyKeys::ADDENDUM, '<p>Apartado</p>');
        // Nobody writes it with an editor
        $settings->set(PrivacyPolicyKeys::APPLIED_TEXT, '<p>Montada</p>');
        $source = $this->app->make(LegalPagesTextSource::class);

        $texts = array_column(array_map(static fn (EditorTextDTO $text): array => ['id' => $text->id, 'text' => $text], [...$source->texts()]), 'text', 'id');
        $this->assertSame([PrivacyPolicyKeys::OWN_TEXT, PrivacyPolicyKeys::ADDENDUM], array_keys($texts));

        $this->assertTrue($source->replace($texts[PrivacyPolicyKeys::ADDENDUM], '<p>Movido</p>'));
        $this->assertSame('<p>Movido</p>', $settings->getStored(PrivacyPolicyKeys::ADDENDUM));
        $this->assertSame('<p>Propio</p>', $settings->getStored(PrivacyPolicyKeys::OWN_TEXT));
    }
}
