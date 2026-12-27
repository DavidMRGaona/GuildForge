<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

final class RetentionLabelsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function resolve(string $html): string
    {
        return $this->app->make(RetentionLabelsInterface::class)->resolve($html);
    }

    #[Test]
    public function the_amounts_follow_the_periods_in_force(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()
            ->with(RetentionPeriodKey::FormerMembers, 8)
            ->with(RetentionPeriodKey::DeletionGrace, 21));

        $this->assertStringStartsWith('durante 8 años. Al terminar ese plazo', $this->resolve('{{plazo_socios}}'));
        $this->assertSame('21 días', $this->resolve('{{plazo_baja}}'));
    }

    #[Test]
    public function one_year_and_one_day_are_singular(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()
            ->with(RetentionPeriodKey::FormerMembers, 1)
            ->with(RetentionPeriodKey::DeletionGrace, 1));

        $this->assertStringStartsWith('durante 1 año. Al terminar', $this->resolve('{{plazo_socios}}'));
        $this->assertSame('1 día', $this->resolve('{{plazo_baja}}'));
    }

    #[Test]
    public function the_inactivity_clause_names_the_period_the_warning_and_who_is_left_out(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());

        $text = $this->resolve('{{plazo_inactividad}}');

        $this->assertStringContainsString('hasta 2 años después de su última actividad', $text);
        $this->assertStringContainsString('Se avisará a su titular 30 días antes de que se cumpla ese plazo', $text);
        $this->assertStringContainsString('si no vuelve a iniciar sesión', $text);
        $this->assertStringNotContainsString('si no responde', $text);
        $this->assertStringContainsString('se anonimizará al terminar el plazo de gracia de esa baja (14 días)', $text);
        $this->assertStringContainsString('Si el aviso rebota o no consta que saliera, la cuenta no se da de baja por inactividad', $text);
        $this->assertStringContainsString('no se aplica a las personas que en ese momento sean socias', $text);
        $this->assertStringContainsString('Las cuentas que desactiva la administración se conservan 2 años desde que se desactivan, o desde la última vez que la administración decide conservarlas, y después se anonimizan', $text);
        $this->assertStringContainsString('Esta baja no se aplica a las personas que en ese momento sean socias ni a las cuentas que tengan algún rol o función en el sitio, además del de usuario. Tampoco se aplica mientras el sitio no pueda comprobar quién es socio. Las cuentas que desactiva la administración', $text);
    }

    #[Test]
    public function a_switched_off_inactivity_period_promises_no_deletion(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountInactivity));

        $text = $this->resolve('{{plazo_inactividad}}');

        $this->assertSame('mientras la cuenta esté activa y hasta que su titular solicite la baja de la cuenta. Las cuentas que desactiva la administración se conservan sin fecha de fin, salvo que la administración las anonimice', $text);
        $this->assertDoesNotMatchRegularExpression('/\d/', $text);
    }

    #[Test]
    public function the_guest_clause_follows_the_period_and_when_it_is_off_keeps_until_asked(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::GuestAnonymization, 120));
        $guests = $this->resolve('{{plazo_invitados}}');
        $this->assertStringContainsString('se anonimizan 120 días después de que acabe aquello en lo que participaron, o de que se cancele,', $guests);
        $this->assertStringNotContainsString('inscripción se cancele', $guests);

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization));
        $off = $this->resolve('{{plazo_invitados}}');

        $this->assertSame('se conservan hasta que se solicite su supresión', $off);
        $this->assertStringNotContainsString('necesarios', $off);
    }

    #[Test]
    public function the_former_members_clause_says_what_happens_at_the_end_and_when_it_is_off_keeps_without_an_end(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $on = $this->resolve('{{plazo_socios}}');

        $this->assertSame('durante 6 años. Al terminar ese plazo, la ficha se anonimiza: quedan el número y el tipo de socio, las fechas de alta y baja, los periodos y las cuotas, sin datos que identifiquen a la persona', $on);

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::FormerMembers));
        $off = $this->resolve('{{plazo_socios}}');

        $this->assertSame('la ficha, ya bloqueada, se conserva sin fecha de fin, con los periodos y las cuotas', $off);
        $this->assertStringNotContainsString('anonimiza', $off);
        $this->assertDoesNotMatchRegularExpression('/\d/', $off);
    }

    #[Test]
    public function the_archived_contacts_label_is_an_amount_in_years(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->assertSame('2 años', $this->resolve('{{plazo_contactos}}'));

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::ArchivedContacts, 1));
        $this->assertSame('1 año', $this->resolve('{{ Plazo_Contactos }}'));
    }

    #[Test]
    public function the_data_requests_label_is_an_amount_in_years(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->assertSame('3 años', $this->resolve('{{plazo_peticiones}}'));

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $this->assertSame('el plazo que la asociación tiene establecido', $this->resolve('{{plazo_peticiones}}'));
    }

    #[Test]
    public function the_internal_logs_clause_has_a_period_none_and_an_unreadable_form(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->assertSame('durante 3 años desde la fecha de cada entrada', $this->resolve('{{plazo_registros}}'));

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::InternalLogs));
        $this->assertSame('sin fecha de fin', $this->resolve('{{plazo_registros}}'));

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $this->assertSame('durante el plazo que la asociación tiene establecido', $this->resolve('{{plazo_registros}}'));
    }

    #[Test]
    public function the_accounting_clause_says_since_when_and_what_waits_longer(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->assertSame('durante 10 años desde que se aprueban las cuentas del ejercicio. Los de una subvención, además, hasta que esté cerrada y pase ese tiempo desde el fin de su justificación. Los de un préstamo, una fianza o dinero de otras personas, al menos hasta que se devuelva', $this->resolve('{{plazo_contabilidad}}'));

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountingRecords));
        $this->assertSame('sin fecha de fin', $this->resolve('{{plazo_contabilidad}}'));

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $this->assertSame('durante el plazo que la asociación tiene establecido', $this->resolve('{{plazo_contabilidad}}'));
        $this->assertTrue(RetentionLabel::AccountingRecords->isClause());
    }

    #[Test]
    public function unreadable_periods_never_show_a_number_or_the_label(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing(RetentionPolicyUnavailableException::malformed()));

        $text = $this->resolve('{{plazo_socios}}|{{plazo_baja}}|{{plazo_inactividad}}|{{plazo_invitados}}|{{plazo_contactos}}');

        $this->assertDoesNotMatchRegularExpression('/\d/', $text);
        $this->assertStringNotContainsString('{{', $text);
        $this->assertStringContainsString('que la asociación tiene establecido', $text);
    }

    #[Test]
    public function any_other_failure_is_treated_the_same(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing(new \RuntimeException('boom')));

        $text = $this->resolve('{{plazo_socios}}');

        $this->assertStringNotContainsString('{{', $text);
        $this->assertDoesNotMatchRegularExpression('/\d/', $text);
    }

    #[Test]
    public function a_text_without_labels_never_reads_the_periods(): void
    {
        $policy = FakeRetentionPolicy::defaults();
        $this->app->instance(RetentionPolicyInterface::class, $policy);

        $this->assertSame('<p>Hola {{nombre}}</p>', $this->resolve('<p>Hola {{nombre}}</p>'));
        $this->assertSame(0, $policy->calls);
    }

    #[Test]
    public function the_public_page_resolves_the_labels_and_still_sanitizes(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_published', '1');
        $settings->set('legal_privacy_content', '<p>Socios: {{plazo_socios}}</p><script>alert(1)</script>');

        $page = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage('politica-de-privacidad');

        $this->assertNotNull($page);
        $this->assertStringContainsString('Socios: durante 6 años. Al terminar ese plazo', $page->content);
        $this->assertStringNotContainsString('<script', $page->content);
    }

    #[Test]
    public function a_label_value_is_escaped(): void
    {
        $this->app->setLocale('es');
        app('translator')->addLines(['legal.retention.years' => '{1} :count <b>año</b>|[2,*] :count <b>años</b>'], 'es');
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());

        $this->assertSame('2 &lt;b&gt;años&lt;/b&gt;', $this->resolve('{{plazo_contactos}}'));
    }

    #[Test]
    public function the_public_page_with_unreadable_periods_still_answers(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_published', '1');
        $settings->set('legal_privacy_content', '<p>Baja: {{plazo_baja}}</p>');

        $this->get('/politica-de-privacidad')->assertOk()->assertDontSee('{{plazo_baja}}', false);
    }

    #[Test]
    public function labels_written_with_spaces_capitals_or_editor_tags_are_filled_in(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());

        $this->assertSame('2 años|2 años|2 años|2 años', $this->resolve('{{ plazo_contactos }}|{{Plazo_Contactos}}|{{&nbsp;plazo_contactos&nbsp;}}|{{<strong>plazo_contactos</strong>}}'));
    }

    #[Test]
    public function a_label_split_by_a_tag_or_an_unknown_one_is_left_as_written(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());

        $this->assertSame('{{plazo_<em>socios</em>}} {{plazo_otro}}', $this->resolve('{{plazo_<em>socios</em>}} {{plazo_otro}}'));
    }

    #[Test]
    public function a_period_is_read_once_per_label_however_many_times_it_is_written(): void
    {
        $policy = FakeRetentionPolicy::defaults();
        $this->app->instance(RetentionPolicyInterface::class, $policy);

        $this->resolve('{{plazo_socios}} {{plazo_socios}} {{plazo_socios}}');

        $this->assertSame(1, $policy->calls);
    }

    #[Test]
    public function the_mail_and_cookie_logs_follow_their_periods(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()
            ->with(RetentionPeriodKey::EmailLog, 45)
            ->with(RetentionPeriodKey::CookieConsentLog, 1));

        $this->assertSame('45 días y 1 año', $this->resolve('{{plazo_correos}} y {{plazo_cookies}}'));
    }

    #[Test]
    public function the_mail_and_cookie_logs_have_a_sentence_without_numbers_when_unreadable(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());

        $text = $this->resolve('{{plazo_correos}}|{{plazo_cookies}}');

        $this->assertSame('el plazo que la asociación tiene establecido|el plazo que la asociación tiene establecido', $text);
    }
}
