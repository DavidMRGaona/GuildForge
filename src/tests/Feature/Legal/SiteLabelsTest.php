<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Cookies\DTOs\DeclaredBrowserStorageDTO;
use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\BrowserStorageRegistryInterface;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;
use App\Application\Legal\Services\SiteLabelsInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Security\Services\ContentSecurityPolicySourcesInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Cookies\Enums\BrowserStorageKind;
use App\Domain\Cookies\Enums\CookieType;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Infrastructure\Legal\LabelFailures;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Modules\ModuleServiceProvider;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\Modules\RegistersBootedModuleProviders;
use Tests\TestCase;

final class SiteLabelsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use RegistersBootedModuleProviders;

    #[Test]
    public function the_table_lists_the_cookies_of_the_core_with_their_real_values(): void
    {
        config(['session.cookie' => 'my-guild-session', 'session.lifetime' => 120]);

        $html = $this->resolve('<p>Antes</p><p>{{tabla_cookies}}</p><p>Después</p>');

        $this->assertStringStartsWith('<p>Antes</p><table><thead><tr><th>Nombre</th><th>Tipo</th><th>Finalidad</th><th>Duración</th></tr></thead>', $html);
        $this->assertStringEndsWith('</tbody></table><p>Después</p>', $html);
        $this->assertStringContainsString('<tr><td>my-guild-session</td><td>Necesaria (propia)</td>', $html);
        $this->assertStringContainsString('<td>2 horas desde la última visita</td>', $html);
        $this->assertStringContainsString('<td>remember_web_*</td>', $html);
        $this->assertStringContainsString('<td>400 días</td>', $html);
        $this->assertSame(4, substr_count($html, '<tr><td>'));
    }

    #[Test]
    public function what_a_module_declares_is_listed_and_escaped(): void
    {
        $this->registerBootedProvider($this->module('any-consent', consent: true));
        $registry = $this->app->make(CookieDeclarationRegistryInterface::class);
        $registry->declare(new DeclaredCookieDTO('guests', 'preferences', 'Dados', 'Recuerda <script>alert(1)</script> & más', '90 días'));
        $registry->declare(new DeclaredCookieDTO('_other', 'own-category', 'Vídeos S.A.', 'Mide', type: CookieType::ThirdParty));

        $html = $this->resolve('{{tabla_cookies}}');

        $this->assertStringContainsString('<tr><td>guests</td><td>De preferencias (propia)</td><td>Recuerda &lt;script&gt;alert(1)&lt;/script&gt; &amp; más</td><td>90 días</td></tr>', $html);
        $this->assertStringContainsString('<tr><td>_other</td><td>De terceros: Vídeos S.A.</td><td>Mide</td><td>Sin indicar</td></tr>', $html);
    }

    #[Test]
    public function the_cookies_are_listed_by_name_whatever_the_order_they_were_declared_in(): void
    {
        $this->registerBootedProvider($this->module('any-consent', consent: true));
        $registry = $this->app->make(CookieDeclarationRegistryInterface::class);
        $registry->declare(new DeclaredCookieDTO('zeta', 'preferences', 'Dados', 'Una', '1 día'));
        $registry->declare(new DeclaredCookieDTO('alfa', 'preferences', 'Dados', 'Otra', '1 día'));

        $html = $this->resolve('{{tabla_cookies}}');
        preg_match_all('#<tr><td>([^<]+)</td>#', $html, $found);
        $sorted = $found[1];
        sort($sorted);

        $this->assertSame($sorted, $found[1]);
        $this->assertContains('alfa', $found[1]);
    }

    #[Test]
    public function without_a_module_that_asks_the_cookies_that_need_consent_are_not_listed(): void
    {
        $registry = $this->app->make(CookieDeclarationRegistryInterface::class);
        $registry->declare(new DeclaredCookieDTO('guests', 'preferences', 'Dados', 'Recuerda', '90 días'));

        // They are never set, as the page says in «Cómo cambiar su elección»
        $this->assertStringNotContainsString('guests', $this->resolve('{{tabla_cookies}}'));
        $this->assertStringContainsString('XSRF-TOKEN', $this->resolve('{{tabla_cookies}}'));

        $this->registerBootedProvider($this->module('any-consent', consent: true));
        $this->assertStringContainsString('<td>guests</td>', $this->resolve('{{tabla_cookies}}'));
    }

    #[Test]
    public function the_cookie_of_the_banner_is_never_left_out_while_its_module_does_not_declare_it(): void
    {
        $this->assertStringNotContainsString('guildforge_cookie_consent', $this->resolve('{{tabla_cookies}}'));

        $this->registerBootedProvider($this->module('cookie-consent'));
        $this->assertStringContainsString('<td>guildforge_cookie_consent</td><td>Necesaria (propia)</td>', $this->resolve('{{tabla_cookies}}'));

        // The module's own words win
        $this->app->make(CookieDeclarationRegistryInterface::class)
            ->declare(new DeclaredCookieDTO('guildforge_cookie_consent', 'necessary', 'Dados', 'Lo que dice el módulo', '1 año'));
        $html = $this->resolve('{{tabla_cookies}}');
        $this->assertSame(1, substr_count($html, 'guildforge_cookie_consent'));
        $this->assertStringContainsString('Lo que dice el módulo', $html);
    }

    #[Test]
    public function a_declaration_that_fails_shows_a_sentence_and_never_part_of_the_table(): void
    {
        $log = Log::spy();
        $this->app->forgetInstance(CookieDeclarationRegistryInterface::class);
        $this->app->afterResolving(CookieDeclarationRegistryInterface::class, function (): void {
            throw new RuntimeException('secret detail');
        });

        // Twice: the container keeps the half-filled registry after the first failure
        foreach ([1, 2] as $_) {
            $html = $this->resolve('<p>{{tabla_cookies}}</p>');
            $this->assertStringContainsString('no se puede mostrar completa en este momento', $html);
            $this->assertStringNotContainsString('<table', $html);
            $this->assertStringNotContainsString('XSRF', $html);
        }

        $log->shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $context['label'] === 'tabla_cookies'
                && $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret detail'),
        );
    }

    #[Test]
    public function a_module_that_should_be_running_and_is_not_leaves_no_table(): void
    {
        $modules = $this->createStub(InactiveModulesInterface::class);
        $modules->method('read')->willReturn(new ModulesNotRunningDTO(inactive: [], broken: ['forum']));
        $this->app->instance(InactiveModulesInterface::class, $modules);

        $this->assertStringNotContainsString('<table', $this->resolve('{{tabla_cookies}}{{tabla_almacenamiento}}'));
    }

    #[Test]
    public function a_disabled_module_does_not_hide_the_table(): void
    {
        $modules = $this->createStub(InactiveModulesInterface::class);
        $modules->method('read')->willReturn(new ModulesNotRunningDTO(inactive: ['forum'], broken: []));
        $this->app->instance(InactiveModulesInterface::class, $modules);

        $this->assertStringContainsString('<table', $this->resolve('{{tabla_cookies}}'));
    }

    #[Test]
    public function the_storage_table_follows_the_modules_running(): void
    {
        $html = $this->resolve('{{tabla_almacenamiento}}');
        $this->assertStringContainsString('<td>themeMode</td>', $html);
        $this->assertStringContainsString('<td>historyKey</td>', $html);
        $this->assertStringContainsString('<td>filament.notifications.redirect</td>', $html);
        $this->assertStringContainsString('<td>Hasta que borre los datos del navegador</td>', $html);
        $this->assertStringNotContainsString('forum', $html);
        // Usage analytics, real time and push are off here
        $this->assertStringNotContainsString('usage-', $html);
        $this->assertStringNotContainsString('pusher', $html);
        $this->assertStringNotContainsString('webPush', $html);

        $this->registerBootedProvider($this->module('forum'));
        $this->assertStringContainsString('<td>guildforge:forum:draft:*</td>', $this->resolve('{{tabla_almacenamiento}}'));

        // What the module declares replaces what the core says for it
        $this->app->make(BrowserStorageRegistryInterface::class)
            ->declare('forum', new DeclaredBrowserStorageDTO('forum.new', 'Algo nuevo', BrowserStorageKind::Session));
        $html = $this->resolve('{{tabla_almacenamiento}}');
        $this->assertStringContainsString('<tr><td>forum.new</td><td>Algo nuevo</td><td>Hasta que cierre la pestaña</td></tr>', $html);
        $this->assertStringNotContainsString('guildforge:forum:draft', $html);
    }

    #[Test]
    public function the_embedded_services_are_the_ones_the_security_policy_lets_in(): void
    {
        $this->assertSame('Este sitio no incrusta vídeos ni publicaciones de otros servicios.', $this->resolve('{{contenido_incrustado}}'));

        $this->app->make(ContentSecurityPolicySourcesInterface::class)
            ->allowFrames(fn (): array => ['https://player.example.com', 'https://embed.example.org']);

        $this->assertStringContainsString('se sirven desde embed.example.org y player.example.com.', $this->resolve('{{contenido_incrustado}}'));
    }

    #[Test]
    public function the_map_is_named_only_when_the_site_shows_it(): void
    {
        $this->assertStringNotContainsString('OpenStreetMap', $this->resolve('{{contenido_incrustado}}'));

        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('location_lat', '42.5956');
        $settings->set('location_lng', '-8.7644');

        $this->assertSame(
            'La página &quot;Nosotros&quot; muestra un mapa de OpenStreetMap, que recibe su dirección IP cuando se carga. Este sitio no incrusta vídeos ni publicaciones de otros servicios.',
            $this->resolve('{{contenido_incrustado}}'),
        );
    }

    #[Test]
    public function changing_the_choice_links_the_preferences_of_the_module_that_asks_for_it(): void
    {
        $this->assertStringContainsString('no tiene un aviso para elegir cookies', $this->resolve('{{cambiar_cookies}}'));

        $this->registerBootedProvider($this->module('any-consent', consent: true));
        $this->assertStringContainsString('desde las preferencias de cookies de este sitio', $this->resolve('{{cambiar_cookies}}'));

        Route::get('/elegir-cookies', fn (): string => '')->name('any-consent.preferences');
        Route::getRoutes()->refreshNameLookups();
        $this->assertStringEndsWith('Para hacerlo, <a href="/elegir-cookies">abra las preferencias de cookies</a>.', $this->resolve('{{cambiar_cookies}}'));
    }

    #[Test]
    public function reporting_from_a_message_is_only_offered_where_there_are_messages(): void
    {
        $this->assertSame('<p>Avise. </p>', $this->resolve('<p>Avise. {{denunciar_contenido}}</p>'));

        $this->app->make(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->assertStringContainsString('mensaje en los mensajes privados, con', $this->resolve('{{denunciar_contenido}}'));

        $this->registerBootedProvider($this->module('forum'));
        $this->assertStringContainsString('mensaje en el foro y los mensajes privados, con', $this->resolve('{{denunciar_contenido}}'));
    }

    #[Test]
    public function the_reasons_told_name_the_forum_only_when_it_runs_and_tells_them(): void
    {
        $label = '{{motivo_decisiones}}';
        $without = $this->resolve($label);

        $this->assertStringContainsString('oculta un mensaje privado suyo', $without);
        $this->assertStringNotContainsString('foro', $without);
        $this->assertStringEndsWith(' Si desactiva su cuenta por incumplir estas condiciones, también le dice el motivo, por correo.', $without);

        // Installed and not running
        $forum = ModuleModel::factory()->enabled()->create(['name' => 'forum', 'version' => '2.5.0', 'installed_at' => now()]);
        $this->assertSame($without, $this->resolve($label));

        $this->registerBootedProvider($this->module('forum'));
        $with = $this->resolve($label);
        $this->assertStringContainsString('un tema o un mensaje suyo del foro, le suspende en el foro', $with);
        $this->assertStringEndsWith(' Si desactiva su cuenta por incumplir estas condiciones, también le dice el motivo, por correo.', $with);
        // Whoever only wrote in a whole discussion is told, never promised the reason
        $this->assertStringContainsString('el motivo lo recibe quien lo abrió', $with);

        // Before it had those notices
        $forum->forceFill(['version' => '2.4.0'])->save();
        $this->assertSame($without, $this->resolve($label));
    }

    #[Test]
    public function when_the_version_of_the_forum_is_not_known_nothing_is_promised_of_it(): void
    {
        $without = $this->resolve('{{motivo_decisiones}}');
        $failures = LabelFailures::count();
        $this->registerBootedProvider($this->module('forum'));

        $this->assertSame($without, $this->resolve('{{motivo_decisiones}}'));
        $this->assertSame($failures + 1, LabelFailures::count(), 'The history never keeps it as what the page says');
    }

    #[Test]
    public function labels_are_read_as_people_type_them_and_the_others_are_left_alone(): void
    {
        $this->assertStringStartsWith('<table>', $this->resolve('<p style="text-align: start">{{ Tabla_Cookies }}</p>'));
        $this->assertStringStartsWith('<table>', $this->resolve('<p>{{<strong>tabla_cookies</strong>}}</p>'));
        // Whatever format the editor left around, and next to other text
        $this->assertStringStartsWith('<table>', $this->resolve('<p><strong>{{tabla_cookies}}</strong></p>'));
        $this->assertStringStartsWith('<table>', $this->resolve('<p><span style="color: red"><em>{{tabla_cookies}}</em></span><br>&nbsp;</p>'));
        $this->assertStringStartsWith('<table>', $this->resolve('<h3>{{tabla_cookies}}</h3>'));
        $this->assertStringStartsWith('<p>Son <strong>estas: </strong></p><table>', $this->resolve('<p>Son <strong>estas: {{tabla_cookies}}</strong></p>'));
        $this->assertSame('<p>{{nombre}} {{plazo_baja}} {{tabla_galletas}}</p>', $this->resolve('<p>{{nombre}} {{plazo_baja}} {{tabla_galletas}}</p>'));
    }

    #[Test]
    public function what_the_labels_give_is_sanitized_with_the_rest_of_the_page(): void
    {
        $labels = $this->createStub(SiteLabelsInterface::class);
        $labels->method('resolve')->willReturn('<p onclick="alert(1)">Texto</p><script>alert(1)</script>');
        $this->app->instance(SiteLabelsInterface::class, $labels);
        $this->app->forgetInstance(LegalPageServiceInterface::class);
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_cookies_published', '1');
        $settings->set('legal_cookies_content', '<p>{{tabla_cookies}}</p>');

        $content = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage('politica-de-cookies')->content ?? '';

        $this->assertSame('<p>Texto</p>', $content);
    }

    #[Test]
    public function the_public_page_keeps_the_table(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_cookies_published', '1');
        $settings->set('legal_cookies_content', '<h2>Cookies</h2><p>{{tabla_cookies}}</p>');

        $content = $this->app->make(LegalPageServiceInterface::class)->getPublishedPage('politica-de-cookies')->content ?? '';

        $this->assertStringContainsString('<td>XSRF-TOKEN</td>', $content);
        $this->assertStringContainsString('<th>Duración</th>', $content);
        $this->assertStringNotContainsString('<p></p>', $content);
        $this->assertStringNotContainsString('{{', $content);
    }

    private function resolve(string $html): string
    {
        return $this->app->make(SiteLabelsInterface::class)->resolve($html);
    }

    private function module(string $name, bool $consent = false): ModuleServiceProvider
    {
        return new class($this->app, $name, $consent) extends ModuleServiceProvider
        {
            public function __construct($app, private readonly string $name, private readonly bool $consent)
            {
                parent::__construct($app);
            }

            public function moduleName(): string
            {
                return $this->name;
            }

            public function providesCookieConsent(): bool
            {
                return $this->consent;
            }
        };
    }
}
