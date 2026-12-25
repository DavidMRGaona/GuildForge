<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalEntityLabel;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Legal\Enums\UsageStatisticsLabel;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Filament\Support\LegalLabels\LegalLabelRow;
use App\Filament\Support\LegalLabels\LegalLabelsCatalog;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

final class LegalLabelsTableTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    /**
     * @return array<string, LegalLabelRow>
     */
    private function rows(bool $privacyPolicy): array
    {
        $rows = [];

        foreach ($this->app->make(LegalLabelsCatalog::class)->groups($privacyPolicy) as $group) {
            foreach ($group->rows as $row) {
                $rows[$row->token] = $row;
            }
        }

        return $rows;
    }

    public function test_every_label_the_site_knows_is_in_the_table_with_its_description(): void
    {
        $rows = $this->rows(true);
        $known = [...array_map(static fn ($l) => $l->token(), LegalEntityLabel::cases()), ...RetentionLabel::tokens(), ...array_map(static fn ($l) => $l->token(), UsageStatisticsLabel::cases())];

        $this->assertEqualsCanonicalizing($known, array_keys($rows));

        foreach ($rows as $row) {
            $this->assertNotSame('', $row->description);
            $this->assertStringNotContainsString('filament.pages.legal.labels_table', $row->description, 'A label has no description in lang: '.$row->token);
            $this->assertStringNotContainsString('filament.pages.legal.labels_table', (string) $row->missing, 'A label has no missing text in lang: '.$row->token);
        }
    }

    public function test_the_other_pages_only_offer_the_data_of_the_association(): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(static fn ($l) => $l->token(), LegalEntityLabel::cases()),
            array_keys($this->rows(false)),
        );
    }

    public function test_the_entity_labels_are_the_ones_the_public_page_fills_in(): void
    {
        // In both directions: a slot added to the page and not to the enum, or the other way round, fails
        $source = (string) file_get_contents(base_path('app/Infrastructure/Services/LegalPageService.php'));
        preg_match_all("/'\{\{(\w+)\}\}'\s*=>/", $source, $found);

        $this->assertEqualsCanonicalizing(
            array_map(static fn (LegalEntityLabel $label): string => $label->value, LegalEntityLabel::cases()),
            $found[1],
            'LegalEntityLabel and the labels LegalPageService fills in differ',
        );

        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_published', '1');
        $content = '';

        foreach (LegalEntityLabel::cases() as $label) {
            $settings->set($label->settingKey(), 'valor-'.$label->value);
            $content .= '<p>'.$label->token().'</p>';
        }
        $settings->set('legal_privacy_content', $content);

        $page = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage('politica-de-privacidad');

        $this->assertNotNull($page);
        $this->assertStringNotContainsString('{{', $page->content);

        foreach (LegalEntityLabel::cases() as $label) {
            $this->assertStringContainsString('valor-'.$label->value, $page->content);
        }
    }

    public function test_an_empty_datum_says_it_is_missing_and_a_filled_one_shows_its_value(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_entity_name', 'Asociación Dados');

        $rows = $this->rows(false);

        $this->assertSame('Asociación Dados', $rows['{{nombre}}']->value);
        $this->assertTrue($rows['{{cif}}']->isMissing());
        $this->assertStringContainsString('Datos de la asociación', (string) $rows['{{cif}}']->missing);
    }

    public function test_without_a_data_protection_email_the_contact_one_is_shown(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_entity_email', 'hola@example.test');

        $this->assertSame('hola@example.test', $this->rows(false)['{{email_dpo}}']->value);
    }

    public function test_the_periods_show_what_the_policy_would_say_now(): void
    {
        $rows = $this->rows(true);

        $this->assertSame('90 días', $rows['{{plazo_propuestas}}']->value);
        $this->assertSame('14 días', $rows['{{plazo_baja}}']->value);
        $this->assertFalse($rows['{{plazo_socios}}']->isMissing());
    }

    public function test_the_statistics_labels_are_missing_until_the_tool_data_are_filled(): void
    {
        $rows = $this->rows(true);

        $this->assertTrue($rows['{{estadisticas_herramienta}}']->isMissing());
        $this->assertTrue($rows['{{estadisticas_proveedor}}']->isMissing());
        $this->assertTrue($rows['{{estadisticas_transferencias}}']->isMissing());
        $this->assertStringContainsString('25 meses', (string) $rows['{{estadisticas_conservacion}}']->value);
    }

    public function test_the_link_to_where_it_is_filled_only_shows_to_whoever_can_open_it(): void
    {
        $this->actingAs($this->editorWithPermissions(['pages.manage']));
        $this->assertNull($this->rows(true)['{{estadisticas_proveedor}}']->link);

        $this->actingAs(UserModel::factory()->admin()->create());
        $row = $this->rows(true)['{{estadisticas_proveedor}}'];
        $this->assertNotNull($row->link);
        $this->assertStringEndsWith('/admin/configuracion/analitica', $row->link);
    }

    public function test_the_page_draws_the_table_closed_with_the_values_as_text(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $this->app->make(SettingsServiceInterface::class)->set('legal_entity_name', '<b>Dados</b> & Co');

        $html = Livewire::test(LegalPagesSettings::class)->html();

        $this->assertStringContainsString('Datos que se rellenan solos', $html);
        $this->assertMatchesRegularExpression('/<details[^>]*class="fi-legal-labels[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/<details[^>]*wire:ignore\.self/', $html);
        $this->assertDoesNotMatchRegularExpression('/<details[^>]*class="fi-legal-labels[^>]*\sopen/', $html);
        $this->assertStringContainsString('&lt;b&gt;Dados&lt;/b&gt; &amp; Co', $html);
        $this->assertStringContainsString('{{estadisticas_herramienta}}', $html);
        $this->assertStringNotContainsStringIgnoringCase('placeholders', $html);
    }

    public function test_a_long_value_is_cut_with_the_option_to_see_it_whole(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $this->app->make(SettingsServiceInterface::class)->set('legal_entity_registry', str_repeat('Registro de asociaciones. ', 12).'FINAL');

        $html = Livewire::test(LegalPagesSettings::class)->html();

        $this->assertStringContainsString('Ver entero', $html);
        $this->assertStringContainsString('FINAL', $html);
    }

    public function test_what_it_shows_now_follows_a_save_while_the_table_keeps_its_own_state(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $page = Livewire::test(LegalPagesSettings::class);
        $this->assertStringNotContainsString('Asociación Nueva', $page->html());

        $page->fillForm(['legal_entity_name' => 'Asociación Nueva'])->call('save')->assertHasNoFormErrors();

        $this->assertStringContainsString('Asociación Nueva', $page->html());
        $this->assertMatchesRegularExpression('/<details[^>]*wire:ignore\.self[^>]*class="fi-legal-labels/', $page->html());
    }
}
