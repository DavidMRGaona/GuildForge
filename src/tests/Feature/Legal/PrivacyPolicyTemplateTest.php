<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyTemplateInterface;
use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Search\Services\SearchIndexerInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Legal\Enums\TemplateDiffOutcome;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use App\Infrastructure\Legal\PrivacyPolicyTemplateService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\Privacy\FakeRetentionPolicy;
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
        $this->assertStringContainsString('"Descargar mis datos"', $content);
        $this->assertStringContainsString('"Darme de baja"', $content);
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
    public function a_dismissed_notice_comes_back_when_a_newer_version_arrives(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Mi política</p>');
        $this->template->dismissCurrentVersion();
        $this->assertFalse($this->template->newerTemplateAvailable());

        $next = new PrivacyPolicyTemplateService($this->settings, $this->app->make(RetentionLabelsInterface::class), PrivacyPolicyTemplate::VERSION + 1);

        $this->assertTrue($next->newerTemplateAvailable());

        $next->markCurrentVersionApplied();
        $this->assertFalse($next->newerTemplateAvailable());
        $this->assertSame((string) (PrivacyPolicyTemplate::VERSION + 1), $this->settings->getStored(PrivacyPolicyTemplateService::VERSION_KEY));
    }

    #[Test]
    public function the_differences_show_the_clause_as_the_page_says_it_not_the_label(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization));
        $this->settings->set('legal_privacy_content', '<p>Mi política</p>');

        $added = implode("\n", array_column(array_filter($this->template->diffWithSavedText()->lines, static fn (array $line): bool => $line['type'] === 'added'), 'text'));

        $this->assertStringContainsString('Conservación tras dejar de ser socio: durante 6 años. Al terminar ese plazo', $added);
        $this->assertStringContainsString('se conservan hasta que se solicite su supresión.', $added);
        $this->assertStringNotContainsString('{{plazo_', $added);
    }

    #[Test]
    public function two_texts_with_the_same_clauses_written_differently_have_no_differences_in_words(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $withLabels = str_replace('{{plazo_socios}}', '{{ Plazo_Socios }}', $this->template->content());
        $this->settings->set('legal_privacy_content', $withLabels);

        $this->assertContains($this->template->diffWithSavedText()->outcome, [TemplateDiffOutcome::FormattingOnly, TemplateDiffOutcome::Identical]);
    }

    #[Test]
    public function the_stored_state_follows_the_text_and_the_version_but_not_a_dismissal(): void
    {
        $this->settings->set('legal_privacy_content', '<p>Uno</p>');
        $before = $this->template->storedState();

        $this->template->dismissCurrentVersion();
        $this->assertSame($before, $this->template->storedState());

        $this->template->markCurrentVersionApplied();
        $withVersion = $this->template->storedState();
        $this->assertNotSame($before, $withVersion);

        $this->settings->set('legal_privacy_content', '<p>Dos</p>');
        $this->assertNotSame($withVersion, $this->template->storedState());
    }

    #[Test]
    public function a_notice_that_cannot_be_worked_out_is_not_shown_and_is_logged_without_the_text(): void
    {
        $settings = Mockery::mock(SettingsServiceInterface::class);
        $settings->shouldReceive('getStored')->andThrow(new RuntimeException('secret text of the policy'));
        Log::shouldReceive('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['exception' => RuntimeException::class] && ! str_contains($message, 'secret'));

        $service = new PrivacyPolicyTemplateService($settings, $this->app->make(RetentionLabelsInterface::class));

        $this->assertFalse($service->newerTemplateAvailable());
    }

    #[Test]
    public function the_template_carries_the_decided_texts(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('<h2>3. Contacto para protección de datos</h2>', $content);
        $this->assertStringContainsString('Para cualquier cuestión sobre sus datos personales puede escribir a {{email_dpo}}.', $content);
        $this->assertStringContainsString('Algunos proveedores que usamos pueden tratar datos fuera del Espacio Económico Europeo (alojamiento de imágenes, envío de correo y envío del boletín). Cuando es así, solo lo hacemos con una decisión de adecuación de la Comisión Europea o con las garantías adecuadas del artículo 46 del RGPD.', $content);
        $this->assertStringContainsString('<p>El servicio de notificaciones de su navegador y el servicio de mapas también pueden tratar datos fuera del Espacio Económico Europeo. No los contrata la asociación y se rigen por sus propias políticas de privacidad.</p>', $content);
        $this->assertStringNotContainsString('envío del boletín y notificaciones del navegador', $content);
        $this->assertStringContainsString('Tratamos sus datos solo cuando hay una base legal del artículo 6 del RGPD, que indicamos para cada uso. Si la base es su consentimiento, se lo pediremos antes y podrá retirarlo cuando quiera.', $content);
        $this->assertStringContainsString('Esto cierra su cuenta en la web. No es la baja como socio: para eso, escriba a la asociación.', $content);
        $this->assertStringContainsString('Los proveedores que tratan los datos por encargo nuestro, con el contrato que exige el artículo 28 del RGPD:', $content);
        $this->assertStringNotContainsString('DNI/NIE', $content);
        $this->assertStringNotContainsString('No se realizan transferencias internacionales', $content);
        $this->assertStringNotContainsString('siempre requeriremos su consentimiento', $content);
    }

    #[Test]
    public function every_use_names_its_legal_basis_whether_giving_the_data_is_required_and_how_long_it_is_kept(): void
    {
        $blocks = array_slice(explode('<h3>', $this->template->content()), 1);

        $this->assertNotEmpty($blocks);
        foreach ($blocks as $block) {
            $title = strstr($block, '</h3>', true);
            $this->assertStringContainsString('<strong>Base legal:</strong>', $block, "Use without a legal basis: {$title}");
            $this->assertStringContainsString('<strong>Obligatorio:</strong>', $block, "Use without saying if it is required: {$title}");
            $this->assertStringContainsString('<strong>Conservación:</strong>', $block, "Use without a retention: {$title}");
            $this->assertMatchesRegularExpression('/art\. 6\.1\.[a-f]/', $block, "Use without an article: {$title}");
        }
    }

    #[Test]
    public function the_template_has_no_semicolons_or_angle_quotes_in_what_people_read(): void
    {
        $text = strip_tags($this->template->content());
        $text = (string) preg_replace('/&[a-z]+;/', '', $text);

        $this->assertStringNotContainsString(';', $text);
        $this->assertStringNotContainsString('«', $text);
        $this->assertStringNotContainsString('»', $text);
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
    public function the_corrections_of_fact_are_in_the_template(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('En algunas actividades puede hacerlo sin cuenta.', $content);
        $this->assertStringNotContainsString('con o sin cuenta', $content);
        $this->assertStringContainsString('lo que publicó en el foro se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas', $content);
        $this->assertStringContainsString('los avisos sobre su cuenta y sobre lo que usted ha solicitado o le afecta directamente (inscripciones, reservas, cuotas, suspensiones del foro o la fecha elegida en una encuesta), sí. Los demás puede elegirlos en sus ajustes.', $content);
        $this->assertStringContainsString('Inscripciones, reservas y respuestas a encuestas de quien tiene cuenta: mientras la cuenta exista. Al anonimizarla, quedan sin datos que identifiquen a la persona.', $content);
        $this->assertStringContainsString('una huella de su dirección IP que por sí sola no permite recuperarla', $content);
        $this->assertStringNotContainsString('irreversible', $content);
        $this->assertStringContainsString('seudónimo que cambia cada día', $content);
        $this->assertStringContainsString('dónde se pulsa y hasta dónde se baja', $content);
        $this->assertStringContainsString('no medimos nada', $content);
        $this->assertStringNotContainsString('Umami', $content);
    }

    #[Test]
    public function photographs_distinguish_consent_from_legitimate_interest_and_say_how_long_they_stay(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('su consentimiento (art. 6.1.a RGPD) para las fotografías en las que usted es protagonista y, siempre, para las de menores.', $content);
        $this->assertStringContainsString('se publican por el interés legítimo de la asociación en difundir lo que hace (art. 6.1.f RGPD)', $content);
        $this->assertStringContainsString('no publicamos fotografías en las que usted sea protagonista.', $content);
        $this->assertStringNotContainsString('se le identifique', $content);
        $this->assertStringContainsString('hasta que retire su consentimiento, se oponga o pida que se retire la fotografía.', $content);
        $this->assertStringContainsString('hasta que la persona retire su consentimiento, se oponga o pida que se retire la fotografía.', $content);
        $this->assertStringContainsString('A partir de los 14 años, el propio menor puede dar su consentimiento.', $content);
    }

    #[Test]
    public function recipients_name_the_browser_notification_service_apart_from_the_processors(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('<li>El servicio de notificaciones que elige su navegador, si activa las notificaciones del navegador. Solo recibe un identificador del aviso, nunca su contenido.</li>', $content);
        $this->assertStringContainsString('almacenamiento de imágenes, medición de uso (si la asociación la tiene activada) y, si está suscrito, envío del boletín.</li>', $content);
        $this->assertStringNotContainsString('almacenamiento de imágenes y notificaciones del navegador', $content);
        $this->assertStringNotContainsString('No se cederán datos personales a terceros', $content);
        $this->assertStringContainsString('<p>Sus datos los reciben:</p>', $content);
    }

    #[Test]
    public function the_missing_categories_and_their_mentions_in_the_uses_are_there(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('<li><strong>Datos de participación:</strong> inscripciones, mesas, torneos y reservas.</li>', $content);
        $this->assertStringContainsString('<li><strong>Datos de acceso:</strong> contraseña (guardada de forma que nadie puede leerla), la fecha de su última actividad y, si lo activa, la configuración del doble factor.</li>', $content);
        $this->assertStringContainsString('<li><strong>Anotaciones de la asociación:</strong> notas internas sobre su ficha de socio, sus inscripciones o sus reservas.</li>', $content);
        $this->assertStringContainsString('las anotaciones internas que la asociación pueda hacer sobre su inscripción o su reserva', $content);
        $this->assertStringContainsString('y las notas internas de la asociación sobre su ficha', $content);
        $this->assertStringContainsString('Si lo activa, la configuración del doble factor.', $content);
    }

    #[Test]
    public function the_mail_and_cookie_logs_are_two_sentences_with_their_own_labels(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('Registro de los correos que le enviamos (destinatario, asunto y estado de cada uno): durante {{plazo_correos}}. Si se anonimiza su cuenta, su dirección verificada actual se quita del registro enseguida y las anteriores desaparecen al cumplirse ese plazo.', $content);
        $this->assertStringContainsString('Registro de su elección sobre las cookies: mientras su elección valga y, después, durante {{plazo_cookies}}.', $content);
        $this->assertStringNotContainsString('mientras sean necesarios para demostrarlos', $content);
    }

    #[Test]
    public function the_review_corrections_are_in_the_template(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('medición de uso (si la asociación la tiene activada)', $content);
        $this->assertStringContainsString('una reproducción de la visita', $content);
        $this->assertStringContainsString('<h2>13. Estadísticas de uso</h2>', $content);
        $this->assertStringContainsString('<h2>14. Modificaciones de la política de privacidad</h2>', $content);
        $this->assertStringContainsString('<li>{{estadisticas_proveedor}}</li>', $content);
        $this->assertStringContainsString('<p>{{estadisticas_transferencias}}</p>', $content);
        $this->assertStringNotContainsString('a los 90 días por defecto', $content);
        $this->assertStringContainsString('se conservan {{plazo_propuestas}} y después se borran', $content);
        // The period of the measurement data is read when the page is shown, from the page of analytics (core#1306)
        $this->assertStringContainsString('<li>{{estadisticas_conservacion}}</li>', $content);
        $this->assertStringContainsString('Si vuelve a hacerse socio, se recupera, siempre que no se haya anonimizado.', $content);
        $this->assertStringContainsString('la aplicación no guarda un registro de los accesos. Los errores del servidor pueden llevar una dirección IP y se borran, como máximo, a los 14 días.', $content);
        $this->assertStringNotContainsString('nunca va junto a ningún dato de su cuenta', $content);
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
    public function the_second_review_adds_what_the_site_really_does(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('Usted también puede verla si pide una copia de sus datos.', $content);
        $this->assertStringContainsString('Si usted lo pide, la asociación puede vaciarla antes de tiempo.', $content);
        $this->assertStringContainsString('Guardamos además la fecha de su última actividad', $content);
        $this->assertStringContainsString('<li>Copia de sus datos que usted pide con "Descargar mis datos": el archivo y la fecha en que la pidió se borran a los 7 días de estar lista.</li>', $content);
        $this->assertStringContainsString('Al darse de baja se borra la copia de datos que tuviera y se cancelan sus plazas en eventos, mesas y torneos que no han empezado. También sale de las campañas que no han terminado y se retira su solicitud pendiente. Recuperar la cuenta no las devuelve.', $content);
        $this->assertStringContainsString('por un interés legítimo de la asociación, y en algunos casos puede no tener fecha de fin', $content);
        $this->assertStringContainsString('<li>Copias de seguridad: lo que se borra puede seguir en ellas hasta que se renuevan.</li>', $content);
        $this->assertStringContainsString('<h3>Prevención de inscripciones repetidas</h3>', $content);
        $this->assertStringContainsString('<h3>Mesas de juego y campañas</h3>', $content);
        $this->assertStringContainsString('<h3>Contactos de otras organizaciones</h3>', $content);
        $this->assertStringContainsString('<h3>Anuncios en otras plataformas</h3>', $content);
        $this->assertStringContainsString('durante {{plazo_contactos}} desde que se archiva', $content);
        $this->assertStringContainsString('Si da de baja su cuenta, puede seguir recibiéndolo durante el plazo de gracia ({{plazo_baja}})', $content);
        $this->assertStringContainsString('Hasta entonces solo guardamos que la marcó, durante 30 días como máximo.', $content);
        $this->assertStringContainsString('las plataformas de anuncios, que pueden tratar lo que se anuncia, incluido el nombre público del autor de un artículo', $content);
    }

    #[Test]
    public function the_page_shows_the_former_members_clause_without_an_end_when_the_period_is_off(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::FormerMembers));
        $this->settings->set('legal_privacy_published', '1');
        $this->settings->set('legal_privacy_content', $this->template->content());

        $page = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage('politica-de-privacidad');

        $this->assertNotNull($page);
        $this->assertStringContainsString('Conservación tras dejar de ser socio: la ficha, ya bloqueada, se conserva sin fecha de fin, con los periodos y las cuotas.', $page->content);
        $this->assertStringNotContainsString('Al terminar ese plazo, la ficha se anonimiza', $page->content);
        $this->assertStringNotContainsString('{{', $page->content);
    }

    #[Test]
    public function the_third_review_corrects_the_sentences_and_adds_the_missing_blocks(): void
    {
        $content = $this->template->content();

        foreach (['Logros', 'Portal de transparencia', 'Propuestas y ventanas emergentes', 'Convivencia y moderación', 'Historial de roles y accesos de la administración', 'Quién gestiona cada cosa'] as $title) {
            $this->assertStringContainsString('<h3>'.$title.'</h3>', $content);
        }
        $this->assertStringContainsString('se cancelan sus plazas en eventos, mesas y torneos que no han empezado, y recuperar la cuenta no las devuelve.', $content);
        $this->assertStringContainsString('Solo los artículos llevan el nombre público del autor.', $content);
        $this->assertStringContainsString('Los teléfonos de WhatsApp se guardan hasta que la persona pide que se quiten.', $content);
        $this->assertStringContainsString('Si participa en un torneo, cualquiera puede ver su nombre público en la lista de inscritos', $content);
        $this->assertStringContainsString('Si dirige una mesa o una campaña, cualquiera puede ver su nombre público, salvo que elija no mostrarlo.', $content);
        $this->assertStringContainsString('hasta que la encuesta se cierra o, si no se cierra, hasta que termina y pasa el plazo', $content);
        $this->assertStringContainsString('Las respuestas de las encuestas anónimas no se pueden relacionar con nadie', $content);
        $this->assertStringContainsString('guardamos un identificador de su correo cifrado. Después, durante 30 días, guardamos una huella', $content);
        $this->assertStringContainsString('Los servicios de contenido incrustado en el foro (YouTube, Vimeo, Twitch, Reddit, X, Bluesky, Instagram o TikTok), solo si usted carga ese contenido o ha aceptado sus cookies. Reciben su dirección IP.', $content);
        $this->assertStringContainsString('siguen lo indicado para las personas invitadas en el apartado 7', $content);
        $this->assertStringContainsString('obtiene una copia de sus datos (derechos de acceso y portabilidad)', $content);
        $this->assertStringNotContainsString('copia de los datos que tenemos sobre usted', $content);
        $this->assertStringContainsString('el foro, los mensajes privados, las cookies', $content);
        $this->assertStringContainsString('Si sigue siendo socio, su ficha se mantiene y solo se separa de su cuenta.', $content);
        $this->assertStringContainsString('una imagen de cabecera', $content);
    }

    #[Test]
    public function the_data_requests_block_and_period_are_in_the_template(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('<h3>Peticiones sobre sus datos</h3>', $content);
        $this->assertStringContainsString('una huella de su correo que por sí sola no permite recuperarlo', $content);
        $this->assertStringContainsString('No guardamos el correo ni el resto de sus datos.', $content);
        $this->assertStringContainsString('durante {{plazo_peticiones}} desde que se atienden', $content);
    }

    #[Test]
    public function the_reasons_of_what_is_decided_about_somebody_and_how_long_they_stay_are_in_the_template(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('Si la administración desactiva su cuenta y le comunica el motivo, también lo guardamos.', $content);
        $this->assertStringContainsString('El motivo de un mensaje ocultado se guarda mientras exista el mensaje, y el de una cuenta desactivada, mientras siga desactivada.', $content);
        $this->assertStringContainsString('<li>El motivo de un mensaje privado ocultado: mientras exista el mensaje.', $content);
    }

    /** They carry a key of the site: with the key somebody could try values until one matches (core#1326) */
    #[Test]
    public function no_fingerprint_is_said_to_be_impossible_to_undo(): void
    {
        $content = $this->template->content();

        $this->assertDoesNotMatchRegularExpression('/huellas?[^.<]{0,80} que no permiten? recuperar/u', $content);
        $this->assertSame(7, preg_match_all('/huellas?[^.<]{0,80} que por sí solas? no permiten? recuperar/u', $content));
    }

    #[Test]
    public function the_fourth_review_matches_the_template_with_what_the_code_does(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('también para las denuncias de mensajes privados', $content);
        $this->assertStringContainsString('consentimiento (art. 6.1.a) para quien da su teléfono. Para las imágenes, lo indicado en "Fotografías".', $content);
        $this->assertStringContainsString('Sus preferencias se guardan para prestarle el servicio como usted lo elige (art. 6.1.b).', $content);
        $this->assertStringContainsString('Si elige "Recordarme"', $content);
        $this->assertStringContainsString('Datos fiscales y contables: mientras hagan falta para justificar las cuentas, una subvención o una deuda.', $content);
        $this->assertStringNotContainsString('Código de Comercio', $content);
        $this->assertStringContainsString('como el inventario, los contactos, los eventos, las páginas legales, los torneos o las encuestas', $content);
        $this->assertStringContainsString('Si ya no es socio, su ficha sigue bloqueada hasta que termine el plazo del apartado 7. Si sigue siendo socio, su ficha se mantiene', $content);
        $this->assertStringNotContainsString('. Si es por ley, se bloquea', $content);
        $this->assertStringContainsString('Si sabe que se ha registrado un menor de 14 años sin ese consentimiento, borrará sus datos.', $content);
        $this->assertStringContainsString('salvo que la asociación haya desactivado ese plazo', $content);
        $this->assertStringContainsString('quién de la administración lo atendió', $content);
        $this->assertStringContainsString('Conversaciones de mensajes privados ligadas a una actividad: se borran 180 días después de cerrarse.', $content);
    }

    #[Test]
    public function the_internal_logs_are_split_and_follow_the_common_period(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('<h3>Historial de roles y accesos de la administración</h3>', $content);
        $this->assertStringContainsString('<h3>Quién gestiona cada cosa</h3>', $content);
        $this->assertStringContainsString('Historial de roles, accesos de la administración como otra cuenta y registro de la moderación del foro: {{plazo_registros}}. De un rol que la persona sigue teniendo se conserva la entrada que lo explica. Los accesos cuentan desde que terminan. Las denuncias del foro, desde que se resuelven, y las suspensiones, desde que terminan.', $content);
        $this->assertStringContainsString('Al anonimizar la cuenta se quitan los motivos de lo que se decidió sobre ella y queda qué se hizo y cuándo, sin su nombre.', $content);
        $this->assertStringContainsString('mientras exista lo que se gestiona', $content);
        $this->assertStringNotContainsString('de momento sin plazo', strtolower($content));
        $this->assertStringNotContainsString('sin plazo de borrado', $content);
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

    #[Test]
    public function the_fifth_review_fixes_the_sentences_the_code_does_not_back(): void
    {
        $content = $this->template->content();

        $this->assertStringContainsString('Guardamos quién respondió cada solicitud o propuesta, y solo lo ve quien gestiona el portal.', $content);
        $this->assertStringContainsString('en los mensajes privados pierden el texto al momento', $content);
        $this->assertStringContainsString('Los correos opcionales se envían por el interés legítimo de la asociación en informarle de lo que le puede interesar (art. 6.1.f), y puede desactivarlos cuando quiera.', $content);
        $this->assertStringContainsString('Sus preferencias se guardan para prestarle el servicio como usted lo elige (art. 6.1.b).', $content);
        $this->assertStringContainsString('Si alguien denuncia un mensaje, la moderación ve una copia de ese mensaje y de los cercanos.', $content);
        $this->assertStringContainsString('El registro de la moderación del foro, {{plazo_registros}}. Las denuncias del foro cuentan desde que se resuelven y las suspensiones desde que terminan. No se borran una denuncia abierta, una suspensión en vigor ni la última entrada que explica por qué algo sigue oculto.', $content);
        $this->assertStringContainsString('Pueden publicarse también en los canales de la asociación en otras plataformas.', $content);
        $this->assertStringContainsString('en las rondas con sus resultados y en la clasificación', $content);
        $this->assertStringContainsString('y WhatsApp recibe además ese teléfono', $content);
        $this->assertStringContainsString('la identificación fiscal de quien emite una factura', $content);
        $this->assertStringContainsString('La contabilidad es distinta: sus anotaciones se conservan lo que obliga la ley, aunque se anonimice la cuenta', $content);
        $this->assertStringContainsString('También sale de las campañas que no han terminado y se retira su solicitud pendiente.', $content);
        $this->assertStringContainsString('para los roles que tiene e interés legítimo en la seguridad del sitio (art. 6.1.f) para su historial y los accesos', $content);
        $this->assertStringContainsString('tras anonimizar la cuenta queda una huella de ellas, sin fecha de fin', $content);
        $this->assertStringContainsString('con la forma y la referencia del pago y sus notas', $content);
        $this->assertStringContainsString('hasta que cierre sesión o caduque', $content);
        $this->assertStringNotContainsString('guardada cifrada', $content);
    }
}
