<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Legal\Services\SiteLabelsInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalEntityLabel;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Legal\Enums\SiteLabel;
use App\Domain\Legal\Enums\UsageStatisticsLabel;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Filament\Support\LegalLabels\LegalLabelRow;
use App\Filament\Support\LegalLabels\LegalLabelsCatalog;
use App\Filament\Support\LegalLabels\LegalTextPage;
use App\Infrastructure\Legal\Templates\CookiePolicyTemplate;
use App\Infrastructure\Legal\Templates\LegalNoticeTemplate;
use App\Infrastructure\Legal\Templates\TermsTemplate;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Legal\ReviewedPrivacyPolicy;
use Tests\TestCase;

final class LegalLabelsTableTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    /**
     * @return array<string, LegalLabelRow>
     */
    private function rows(LegalTextPage $page): array
    {
        $rows = [];

        foreach ($this->app->make(LegalLabelsCatalog::class)->groups($page) as $group) {
            foreach ($group->rows as $row) {
                $rows[$row->token] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  list<LegalEntityLabel|RetentionLabel|SiteLabel|UsageStatisticsLabel>  $labels
     * @return list<string>
     */
    private function tokens(array $labels): array
    {
        return array_map(static fn (LegalEntityLabel|RetentionLabel|SiteLabel|UsageStatisticsLabel $label): string => $label->token(), $labels);
    }

    /**
     * @return array<string, array{LegalTextPage, list<LegalEntityLabel|RetentionLabel|SiteLabel|UsageStatisticsLabel>, string}>
     */
    public static function pages(): array
    {
        return [
            'privacy policy' => [LegalTextPage::PrivacyPolicy, [...RetentionLabel::cases(), ...UsageStatisticsLabel::cases()], ReviewedPrivacyPolicy::content()],
            'legal notice' => [LegalTextPage::LegalNotice, [], LegalNoticeTemplate::content()],
            'cookie policy' => [LegalTextPage::CookiePolicy, [SiteLabel::Cookies, SiteLabel::BrowserStorage, SiteLabel::EmbeddedContent, SiteLabel::ChangeCookies], CookiePolicyTemplate::content()],
            'terms' => [LegalTextPage::Terms, [SiteLabel::ReportContent, SiteLabel::DecisionReasons], TermsTemplate::content()],
        ];
    }

    public function test_every_label_the_site_knows_is_in_the_table_of_some_page_with_its_texts(): void
    {
        $offered = [];

        foreach (LegalTextPage::cases() as $page) {
            $this->assertStringNotContainsString('labels_table', $page->note());

            foreach ($this->rows($page) as $token => $row) {
                $offered[$token] = true;
                $this->assertNotSame('', $row->description);
                $this->assertStringNotContainsString('filament.pages.legal.labels_table', $row->description, 'A label has no description in lang: '.$token);
                $this->assertStringNotContainsString('filament.pages.legal.labels_table', (string) $row->missing, 'A label has no missing text in lang: '.$token);
            }
        }

        $known = $this->tokens([...LegalEntityLabel::cases(), ...RetentionLabel::cases(), ...UsageStatisticsLabel::cases(), ...SiteLabel::cases()]);
        $this->assertEqualsCanonicalizing($known, array_keys($offered));
    }

    /**
     * @param  list<LegalEntityLabel|RetentionLabel|SiteLabel|UsageStatisticsLabel>  $own
     */
    #[DataProvider('pages')]
    public function test_each_page_offers_the_data_of_the_association_and_its_own_labels_only(LegalTextPage $page, array $own, string $template): void
    {
        $offered = array_keys($this->rows($page));

        $this->assertEqualsCanonicalizing($this->tokens([...LegalEntityLabel::cases(), ...$own]), $offered);

        // Its template holds no label its table does not explain, and uses every one of its own of the site
        preg_match_all('/\{\{\w+\}\}/', $template, $used);
        $this->assertSame([], array_values(array_diff($used[0], $offered)));
        $this->assertSame([], array_values(array_diff($this->tokens($page->siteLabels()), $used[0])));
    }

    public function test_a_table_of_the_site_says_how_many_rows_it_has_and_which(): void
    {
        $rows = $this->rows(LegalTextPage::CookiePolicy);

        $this->assertMatchesRegularExpression('/^Una tabla con \d+ filas: /', (string) $rows['{{tabla_cookies}}']->value);
        $this->assertStringContainsString('XSRF-TOKEN, ', (string) $rows['{{tabla_cookies}}']->value);
        $this->assertStringContainsString('Una tabla con', (string) $rows['{{tabla_almacenamiento}}']->value);
        $this->assertStringNotContainsString('<', (string) $rows['{{tabla_almacenamiento}}']->value);
        $this->assertStringContainsString('no tiene un aviso para elegir cookies', (string) $rows['{{cambiar_cookies}}']->value);
    }

    public function test_what_the_page_could_not_say_is_missing(): void
    {
        // Messages are off and there is no forum: nowhere to report
        $this->assertTrue($this->rows(LegalTextPage::Terms)['{{denunciar_contenido}}']->isMissing());

        $this->app->make(SettingsServiceInterface::class)->set('messaging_open_to', 'public_names');
        $this->assertStringContainsString('los mensajes privados', (string) $this->rows(LegalTextPage::Terms)['{{denunciar_contenido}}']->value);

        $this->app->bind(SiteLabelsInterface::class, static fn (): SiteLabelsInterface => new class implements SiteLabelsInterface
        {
            public function resolve(string $html): string
            {
                $label = SiteLabel::fromName(trim($html, '{}'));

                return $label instanceof SiteLabel ? '<p>'.e((string) __('cookies.unavailable.'.$label->value)).'</p>' : $html;
            }
        });

        foreach (LegalTextPage::CookiePolicy->siteLabels() as $label) {
            $this->assertTrue($this->rows(LegalTextPage::CookiePolicy)[$label->token()]->isMissing(), $label->value);
        }
    }

    public function test_each_tab_draws_the_table_of_its_own_page(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $html = Livewire::test(LegalPagesSettings::class)->html();
        $starts = [];

        foreach (LegalTextPage::cases() as $page) {
            $start = strpos($html, 'data.legal_'.$page->value.'_published');
            $this->assertIsInt($start, $page->value);
            $starts[$page->value] = $start;
        }

        asort($starts);

        foreach (array_keys($starts) as $index => $name) {
            $end = array_values($starts)[$index + 1] ?? strlen($html);
            $tab = substr($html, $starts[$name], $end - $starts[$name]);
            preg_match_all('/<code[^>]*>(\{\{\w+\}\})<\/code>/', $tab, $drawn);

            $this->assertEqualsCanonicalizing(array_keys($this->rows(LegalTextPage::from($name))), $drawn[1], $name);
            $this->assertStringContainsString(e(LegalTextPage::from($name)->note()), $tab, $name);
        }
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

        $rows = $this->rows(LegalTextPage::LegalNotice);

        $this->assertSame('Asociación Dados', $rows['{{nombre}}']->value);
        $this->assertTrue($rows['{{cif}}']->isMissing());
        $this->assertStringContainsString('Datos de la asociación', (string) $rows['{{cif}}']->missing);
    }

    public function test_without_a_data_protection_email_the_contact_one_is_shown(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_entity_email', 'hola@example.test');

        $this->assertSame('hola@example.test', $this->rows(LegalTextPage::LegalNotice)['{{email_dpo}}']->value);
    }

    public function test_the_periods_show_what_the_policy_would_say_now(): void
    {
        $rows = $this->rows(LegalTextPage::PrivacyPolicy);

        $this->assertSame('90 días', $rows['{{plazo_propuestas}}']->value);
        $this->assertSame('14 días', $rows['{{plazo_baja}}']->value);
        $this->assertFalse($rows['{{plazo_socios}}']->isMissing());
    }

    public function test_the_statistics_labels_are_missing_until_the_tool_data_are_filled(): void
    {
        $rows = $this->rows(LegalTextPage::PrivacyPolicy);

        $this->assertTrue($rows['{{estadisticas_herramienta}}']->isMissing());
        $this->assertTrue($rows['{{estadisticas_proveedor}}']->isMissing());
        $this->assertTrue($rows['{{estadisticas_transferencias}}']->isMissing());
        $this->assertStringContainsString('25 meses', (string) $rows['{{estadisticas_conservacion}}']->value);
    }

    public function test_the_link_to_where_it_is_filled_only_shows_to_whoever_can_open_it(): void
    {
        $this->actingAs($this->editorWithPermissions(['pages.manage']));
        $this->assertNull($this->rows(LegalTextPage::PrivacyPolicy)['{{estadisticas_proveedor}}']->link);

        $this->actingAs(UserModel::factory()->admin()->create());
        $row = $this->rows(LegalTextPage::PrivacyPolicy)['{{estadisticas_proveedor}}'];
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
