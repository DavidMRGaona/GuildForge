<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Proposals\DTOs\ProposalSettingsDTO;
use App\Application\Proposals\DTOs\ProposalTypeSettingsDTO;
use App\Application\Proposals\Services\ProposalSettingsServiceInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

final class UsageStatisticsLabelsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function resolve(string $html): string
    {
        return $this->app->make(RetentionLabelsInterface::class)->resolve($html);
    }

    private function save(AnalyticsSettingsDTO $settings): void
    {
        $this->app->make(AnalyticsSettingsServiceInterface::class)->save($settings);
    }

    #[Test]
    public function a_tool_without_data_removes_its_list_item_and_leaves_no_gap(): void
    {
        $html = "<ul>\n<li>Antes.</li>\n<li>{{estadisticas_herramienta}}</li>\n<li>Después.</li>\n</ul>";

        $this->assertSame("<ul>\n<li>Antes.</li>\n<li>Después.</li>\n</ul>", $this->resolve($html));
    }

    #[Test]
    public function a_paragraph_alone_with_its_label_goes_when_there_is_nothing_to_say(): void
    {
        $this->assertSame('<p>Uno.</p><p>Dos.</p>', $this->resolve('<p>Uno.</p><p>{{estadisticas_transferencias}}</p><p>Dos.</p>'));
    }

    #[Test]
    public function the_name_the_place_and_the_provider_are_three_sentences(): void
    {
        $this->save(new AnalyticsSettingsDTO(toolName: 'Herramienta de ejemplo', toolHostedIn: 'la Unión Europea', toolProvider: 'Proveedor de ejemplo'));

        $this->assertSame(
            '<li>La herramienta es Herramienta de ejemplo. Está alojada en la Unión Europea. Se sirve a través de Proveedor de ejemplo.</li>',
            $this->resolve('<li>{{estadisticas_herramienta}}</li>'),
        );
    }

    #[Test]
    public function only_the_place_or_only_the_provider_read_as_complete_sentences(): void
    {
        $this->save(new AnalyticsSettingsDTO(toolHostedIn: 'la Unión Europea'));
        $this->assertSame('La herramienta está alojada en la Unión Europea.', $this->resolve('{{estadisticas_herramienta}}'));

        $this->save(new AnalyticsSettingsDTO(toolProvider: 'Proveedor de ejemplo'));
        $this->assertSame('La herramienta se sirve a través de Proveedor de ejemplo.', $this->resolve('{{estadisticas_herramienta}}'));
    }

    #[Test]
    public function a_datum_that_ends_in_a_full_stop_does_not_double_it(): void
    {
        $this->save(new AnalyticsSettingsDTO(toolName: 'Medidor Inc.', toolProvider: 'Ejemplo, S.L.'));

        $this->assertSame('La herramienta es Medidor Inc. Se sirve a través de Ejemplo, S.L.', $this->resolve('{{estadisticas_herramienta}}'));
    }

    #[Test]
    public function the_provider_is_a_recipient_only_when_it_is_filled(): void
    {
        $this->assertSame('', $this->resolve('{{estadisticas_proveedor}}'));

        $this->save(new AnalyticsSettingsDTO(toolProvider: 'Proveedor de ejemplo'));

        $this->assertSame(
            'El proveedor Proveedor de ejemplo, que sirve la herramienta de estadísticas y recibe lo que se mide.',
            $this->resolve('{{estadisticas_proveedor}}'),
        );
    }

    #[Test]
    public function the_transfer_needs_the_provider_and_the_mark_and_repeats_the_guarantees(): void
    {
        $this->save(new AnalyticsSettingsDTO(toolProvider: 'Proveedor de ejemplo'));
        $this->assertSame('', $this->resolve('{{estadisticas_transferencias}}'));

        $this->save(new AnalyticsSettingsDTO(toolProviderOutsideEea: true));
        $this->assertSame('', $this->resolve('{{estadisticas_transferencias}}'));

        $this->save(new AnalyticsSettingsDTO(toolProvider: 'Proveedor de ejemplo', toolProviderOutsideEea: true));
        $text = $this->resolve('{{estadisticas_transferencias}}');

        $this->assertStringContainsString('El proveedor Proveedor de ejemplo', $text);
        $this->assertStringContainsString('fuera del Espacio Económico Europeo', $text);
        $this->assertStringContainsString('decisión de adecuación de la Comisión Europea', $text);
        $this->assertStringContainsString('artículo 46 del RGPD', $text);
    }

    #[Test]
    public function the_months_kept_are_25_until_somebody_says_otherwise_and_read_in_the_singular(): void
    {
        $this->assertSame('Los datos de medición se guardan 25 meses.', $this->resolve('{{estadisticas_conservacion}}'));

        $this->save(new AnalyticsSettingsDTO(retentionMonths: 1));
        $this->assertStringEndsWith('se guardan 1 mes.', $this->resolve('{{estadisticas_conservacion}}'));

        $this->save(new AnalyticsSettingsDTO(retentionMonths: 13));
        $this->assertStringEndsWith('se guardan 13 meses.', $this->resolve('{{estadisticas_conservacion}}'));
    }

    #[Test]
    public function an_amount_out_of_range_falls_back_to_the_default(): void
    {
        $this->save(new AnalyticsSettingsDTO(retentionMonths: 0));
        $this->assertStringEndsWith('se guardan 25 meses.', $this->resolve('{{estadisticas_conservacion}}'));

        $this->save(new AnalyticsSettingsDTO(retentionMonths: 500));
        $this->assertStringEndsWith('se guardan 25 meses.', $this->resolve('{{estadisticas_conservacion}}'));
    }

    #[Test]
    public function what_people_write_is_escaped_and_never_markup(): void
    {
        $this->save(new AnalyticsSettingsDTO(toolName: 'Tool & Co'));
        $this->assertSame('La herramienta es Tool &amp; Co.', $this->resolve('{{estadisticas_herramienta}}'));

        $this->save(new AnalyticsSettingsDTO(toolName: '<b>Tool</b>', toolProvider: 'Proveedor de ejemplo'));
        $text = $this->resolve('{{estadisticas_herramienta}}');

        $this->assertStringNotContainsString('<b>', $text);
        $this->assertSame('La herramienta se sirve a través de Proveedor de ejemplo.', $text);
    }

    #[Test]
    public function spaces_and_capitals_in_the_label_are_read_like_the_retention_ones(): void
    {
        $this->save(new AnalyticsSettingsDTO(toolProvider: 'Proveedor de ejemplo'));

        $this->assertStringContainsString('Proveedor de ejemplo', $this->resolve('{{ ESTADISTICAS_PROVEEDOR }}'));
    }

    #[Test]
    public function a_label_nobody_knows_is_left_as_it_was_written(): void
    {
        $this->assertSame('<p>{{estadisticas_otra}}</p>', $this->resolve('<p>{{estadisticas_otra}}</p>'));
    }

    #[Test]
    public function when_the_data_cannot_be_read_every_sentence_goes_and_none_is_invented(): void
    {
        $service = Mockery::mock(AnalyticsSettingsServiceInterface::class);
        $service->shouldReceive('current')->andThrow(new RuntimeException('down'));
        $this->app->instance(AnalyticsSettingsServiceInterface::class, $service);

        $html = '<ul><li>{{estadisticas_herramienta}}</li><li>{{estadisticas_proveedor}}</li><li>{{estadisticas_conservacion}}</li></ul><p>{{estadisticas_transferencias}}</p>';

        $this->assertSame('<ul></ul>', $this->resolve($html));
    }

    #[Test]
    public function the_rejected_proposals_period_follows_its_setting(): void
    {
        $this->assertSame('90 días', $this->resolve('{{plazo_propuestas}}'));

        $this->app->make(ProposalSettingsServiceInterface::class)->save(new ProposalSettingsDTO(
            events: new ProposalTypeSettingsDTO,
            articles: new ProposalTypeSettingsDTO,
            rejectedRetentionDays: 30,
        ));
        $this->assertSame('30 días', $this->resolve('{{plazo_propuestas}}'));

        $this->app->make(ProposalSettingsServiceInterface::class)->save(new ProposalSettingsDTO(
            events: new ProposalTypeSettingsDTO,
            articles: new ProposalTypeSettingsDTO,
            rejectedRetentionDays: 1,
        ));
        $this->assertSame('1 día', $this->resolve('{{plazo_propuestas}}'));
    }

    #[Test]
    public function an_unreadable_proposals_period_says_the_one_the_association_has(): void
    {
        $service = Mockery::mock(ProposalSettingsServiceInterface::class);
        $service->shouldReceive('settings')->andThrow(new RuntimeException('down'));
        $this->app->instance(ProposalSettingsServiceInterface::class, $service);

        $this->assertSame('el plazo que la asociación tiene establecido', $this->resolve('{{plazo_propuestas}}'));
    }

    #[Test]
    public function the_html_the_editor_saves_loses_its_empty_list_items(): void
    {
        // What the panel's editor stores: every list item holds a paragraph
        $html = '<ul><li><p>Antes.</p></li><li><p>{{estadisticas_herramienta}}</p></li><li><p>{{estadisticas_proveedor}}</p></li><li><p>Después.</p></li></ul>'
            .'<p>{{estadisticas_transferencias}}</p><p class="x" style="text-align: left">{{ estadisticas_transferencias }}</p>';

        $this->assertSame('<ul><li><p>Antes.</p></li><li><p>Después.</p></li></ul>', $this->resolve($html));
    }

    #[Test]
    public function the_html_the_editor_saves_keeps_its_structure_when_there_is_something_to_say(): void
    {
        $this->save(new AnalyticsSettingsDTO(toolName: 'Herramienta de ejemplo', toolProvider: 'Proveedor de ejemplo'));

        $html = '<ul><li class="a"><p style="text-align: left"><strong>{{estadisticas_proveedor}}</strong></p></li></ul>';

        $this->assertSame(
            '<ul><li class="a"><p style="text-align: left"><strong>El proveedor Proveedor de ejemplo, que sirve la herramienta de estadísticas y recibe lo que se mide.</strong></p></li></ul>',
            $this->resolve($html),
        );
    }

    #[Test]
    public function a_list_item_with_other_text_keeps_it_when_its_label_is_empty(): void
    {
        $this->assertSame('<ul><li><p>Dato: </p></li></ul>', $this->resolve('<ul><li><p>Dato: {{estadisticas_proveedor}}</p></li></ul>'));
    }

    #[Test]
    public function a_label_inside_a_list_item_never_eats_the_neighbour_items(): void
    {
        $html = '<ul><li><p>A</p></li><li><p>{{estadisticas_herramienta}}</p></li></ul><ul><li><p>B</p></li></ul>';

        $this->assertSame('<ul><li><p>A</p></li></ul><ul><li><p>B</p></li></ul>', $this->resolve($html));
    }

    #[Test]
    public function an_empty_label_never_takes_images_rules_cells_or_neighbours_with_it(): void
    {
        $cases = [
            'image in the paragraph before' => '<p><img src="/a.png" alt="a"></p><p>{{estadisticas_transferencias}}</p>',
            'image in the paragraph after' => '<p>{{estadisticas_transferencias}}</p><p><img src="/a.png" alt="a"></p>',
            'image in the same paragraph' => '<p><img src="/a.png" alt="a">{{estadisticas_transferencias}}</p>',
            'image inside the same item' => '<ul><li><p>{{estadisticas_herramienta}}</p><img src="/a.png" alt="a"></li></ul>',
            'neighbour cell' => '<table><tr><td>{{estadisticas_transferencias}}</td><td>Otra celda</td></tr></table>',
            'rule' => '<hr><p>{{estadisticas_transferencias}}</p><hr>',
            'sublist' => '<ul><li><p>{{estadisticas_herramienta}}</p><ul><li><p>Hija</p></li></ul></li></ul>',
            'break' => '<p>Antes<br>{{estadisticas_transferencias}}</p>',
        ];

        foreach ($cases as $name => $html) {
            $resolved = $this->resolve($html);

            foreach (['<img src="/a.png" alt="a">', '<hr>', '<td>Otra celda</td>', 'Hija', '<br>'] as $kept) {
                if (str_contains($html, $kept)) {
                    $this->assertStringContainsString($kept, $resolved, 'Lost '.$kept.' in: '.$name);
                }
            }
            $this->assertStringNotContainsString('estadisticas_', $resolved, $name);
        }
    }

    #[Test]
    public function only_the_label_and_its_inline_wrapper_go_when_it_is_empty(): void
    {
        $this->assertSame('<p>A</p><p>B</p>', $this->resolve('<p>A</p><p><strong>{{estadisticas_transferencias}}</strong></p><p>B</p>'));
        $this->assertSame('<p>A</p><p>B</p>', $this->resolve('<p>A</p><p><a href="/x"><em>{{estadisticas_transferencias}}</em></a></p><p>B</p>'));
        $this->assertSame('<ul><li><p>A</p></li></ul>', $this->resolve('<ul><li><p>A</p></li><li><p><span style="x">{{estadisticas_proveedor}}</span></p></li></ul>'));
    }
}
