<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Enums\ModuleStatus;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleId;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\Modules\ValueObjects\ModuleRequirements;
use App\Domain\Modules\ValueObjects\ModuleVersion;
use App\Infrastructure\Legal\Pieces\PiecesBuilder;
use App\Infrastructure\Legal\Reserves\PolicyReserves;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\Legal\EmptyPieces;
use Tests\Support\Legal\OwnAlphaPieces;
use Tests\Support\Legal\OwnForumPieces;
use Tests\Support\Legal\OwnZetaPieces;
use Tests\TestCase;

/**
 * The privacy policy put together from the modules a site has (core#1285): none, each one alone, several, all,
 * and what happens to a module that cannot say its own text.
 */
final class PrivacyPolicyAssemblerTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * Words only one module has reason to use: a site without the module never reads them.
     *
     * @var array<string, list<string>>
     */
    private const array VOCABULARY = [
        'achievements' => ['logros'],
        'announcements' => ['ventanas emergentes'],
        'channel-notifications' => ['telegram', 'whatsapp', 'discord'],
        'contacts' => ['otras organizaciones'],
        'cookie-consent' => ['elección sobre las cookies'],
        'event-registrations' => ['quien organiza un evento'],
        'forum' => ['foro'],
        'game-tables' => ['mesa', 'campaña'],
        'inventory' => ['inventario'],
        'memberships' => ['ficha de socio', 'cuotas'],
        'newsletter' => ['boletín'],
        'surveys' => ['encuesta'],
        'tournaments' => ['torneo'],
        'transparency' => ['portal de transparencia'],
        'treasury' => ['contabilidad'],
        'venue-bookings' => ['reservas'],
    ];

    /**
     * Words the forum alone may read, which no other site reads.
     *
     * @var array<string, list<string>>
     */
    private const array ONLY_WITH = ['forum' => ['hilo']];

    /**
     * @param  list<string>  $modules  modules that offer nothing of their own and may keep data
     * @param  array<string, class-string>  $own  module => class of the pieces it declares
     * @param  list<string>  $unreadable
     */
    private function assemble(array $modules = [], array $own = [], array $unreadable = [], ?ModulesNotRunningDTO $running = null, ?UninstalledModulesInterface $uninstalled = null): PolicyAssemblyDTO
    {
        $registry = $this->app->make(PrivacyPolicyPiecesRegistryInterface::class);

        foreach ($modules as $module) {
            $registry->markUndeclared($module);
        }

        foreach ($own as $module => $class) {
            $registry->register($class, $module);
        }

        foreach ($unreadable as $module) {
            $registry->markUnreadable($module);
        }

        $inactive = Mockery::mock(InactiveModulesInterface::class);
        $inactive->shouldReceive('read')->andReturn($running ?? new ModulesNotRunningDTO([], []));
        $this->app->forgetScopedInstances();
        $this->app->instance(InactiveModulesInterface::class, $inactive);

        if ($uninstalled instanceof UninstalledModulesInterface) {
            $this->app->instance(UninstalledModulesInterface::class, $uninstalled);
        }

        return $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();
    }

    private function has(string $html, string $needle): void
    {
        $this->assertTrue(str_contains($html, $needle), 'The policy does not read: '.$needle);
    }

    private function lacks(string $html, string $needle): void
    {
        $this->assertFalse(str_contains($html, $needle), 'The policy reads: '.$needle);
    }

    /**
     * What a person reads: the retention labels are filled in too. The label of the guests names a survey
     * whatever the module (lang/es/legal.php, noted in core#1286), so that phrase is left out of the check.
     */
    private function plain(PolicyAssemblyDTO $assembly): string
    {
        $text = mb_strtolower(html_entity_decode(strip_tags($this->app->make(RetentionLabelsInterface::class)->resolve($assembly->html))));

        return str_replace('después de que acabe la actividad o la encuesta', '', $text);
    }

    #[Test]
    public function a_site_without_modules_has_a_complete_policy_that_names_none(): void
    {
        $assembly = $this->assemble();
        $text = $this->plain($assembly);

        $this->assertTrue($assembly->isComplete());
        $this->assertSame([], $assembly->gaps);
        $this->assertSame([], $assembly->reserveModules);
        $this->assertSame([], $assembly->ownTextModules);

        foreach (array_merge_recursive(self::VOCABULARY, self::ONLY_WITH) as $module => $words) {
            foreach ($words as $word) {
                $this->assertFalse(str_contains($text, $word), "A site without {$module} reads «{$word}»");
            }
        }

        foreach (['Inscripciones', 'Reservas', 'Prevención de inscripciones repetidas', 'Foro y mensajes privados'] as $title) {
            $this->assertFalse(str_contains($assembly->html, '<h3>'.$title.'</h3>'), $title);
        }

        $this->has($assembly->html, '<h3>Mensajes privados</h3>');
        $this->has($assembly->html, '<h2>13. Modificaciones de la política de privacidad</h2>');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modules(): array
    {
        return array_combine(PolicyReserves::modules(), array_map(static fn (string $module): array => [$module], PolicyReserves::modules()));
    }

    #[Test]
    #[DataProvider('modules')]
    public function a_module_alone_says_its_own_and_not_a_word_of_the_others(string $module): void
    {
        $assembly = $this->assemble([$module]);
        $text = $this->plain($assembly);

        $this->assertTrue($assembly->isComplete(), $module);
        $this->assertSame([$module], $assembly->reserveModules);

        foreach (array_merge_recursive(self::VOCABULARY, self::ONLY_WITH) as $other => $words) {
            if ($other === $module) {
                continue;
            }

            foreach ($words as $word) {
                $this->assertFalse(str_contains($text, $word), "{$module} alone reads «{$word}» of {$other}");
            }
        }

        foreach (self::VOCABULARY[$module] as $word) {
            $this->assertTrue(str_contains($text, $word), "{$module} alone does not read «{$word}»");
        }
    }

    #[Test]
    public function several_modules_share_the_blocks_and_join_their_phrases(): void
    {
        $assembly = $this->assemble(['venue-bookings', 'tournaments', 'event-registrations']);
        $html = $assembly->html;

        $this->has($html, '<h3>Inscripciones y reservas</h3>');
        $this->has($html, 'para gestionar su plaza en eventos y torneos y sus reservas');
        $this->has($html, 'sobre sus inscripciones o sus reservas');
        $this->has($html, '<strong>Datos de participación:</strong> Inscripciones, torneos y reservas.');
        $this->has($html, 'Se borra cuando empieza el torneo.');
        $this->has($html, 'se cancelan sus plazas en eventos y torneos que no han empezado');
        $this->lacks($this->plain($assembly), 'mesa');
    }

    #[Test]
    public function a_block_follows_what_the_modules_put_in_its_slots(): void
    {
        $this->has($this->assemble(['venue-bookings'])->html, '<h3>Reservas</h3>');
    }

    #[Test]
    public function a_second_module_of_the_same_kind_is_said_once_in_a_list(): void
    {
        $html = $this->assemble(['game-tables', 'tournaments', 'event-registrations', 'surveys'])->html;

        $this->has($html, 'Datos de inscripciones y respuestas a encuestas de quien tiene cuenta');
        $this->has($html, 'quienes se inscriben en una actividad o responden a una encuesta sin tener cuenta');
    }

    #[Test]
    public function the_first_site_of_the_examples_reads_like_this(): void
    {
        $first = $this->assemble(['forum', 'memberships', 'inventory', 'achievements', 'transparency', 'contacts', 'surveys', 'venue-bookings', 'cookie-consent', 'newsletter', 'game-tables', 'announcements', 'channel-notifications', 'event-registrations']);
        $html = $first->html;

        $this->assertTrue($first->isComplete());
        $this->has($html, '<h3>Inscripciones y reservas</h3>');
        $this->has($html, 'para gestionar su plaza en eventos y mesas y sus reservas');
        $this->has($html, 'como los eventos, los contactos, las encuestas o el inventario');
        $this->has($html, 'Se borra cuando termina la mesa.');
        $this->has($html, '<strong>Lo que usted escribe:</strong> Mensajes, respuestas a encuestas y publicaciones.');
        $this->has($html, 'cuando publica un artículo, un evento o una galería, abre una encuesta general o se crea un tema del foro en una categoría que ella elija');
        $this->has($html, 'medición de uso (si la asociación la tiene activada) y envío del boletín (si está suscrito)');
        $this->lacks($html, 'torneo');
    }

    #[Test]
    public function the_second_site_of_the_examples_reads_like_this(): void
    {
        $second = $this->assemble(['surveys', 'tournaments', 'forum', 'inventory', 'memberships', 'cookie-consent', 'contacts', 'newsletter', 'event-registrations', 'announcements']);
        $html = $second->html;

        $this->assertTrue($second->isComplete());
        $this->has($html, '<h3>Inscripciones</h3>');
        $this->has($html, 'para gestionar su plaza en eventos y torneos');
        $this->has($html, 'como los eventos, los torneos, los contactos, las encuestas o el inventario');
        $this->has($html, 'Se borra cuando empieza el torneo.');
        $this->has($html, '<strong>Datos de participación:</strong> Inscripciones y torneos.');
        $this->lacks($html, 'mesa');
        $this->lacks($html, 'reservas');
    }

    #[Test]
    public function a_module_that_publishes_its_pieces_takes_the_place_of_its_reserve(): void
    {
        $assembly = $this->assemble(['contacts'], ['forum' => OwnForumPieces::class]);

        $this->has($assembly->html, 'Conversaciones del foro');
        $this->lacks($assembly->html, '<h3>Foro</h3>');
        $this->assertSame(['forum'], $assembly->ownTextModules);
        $this->assertSame(['contacts'], $assembly->reserveModules);
        $this->has($assembly->html, '<strong>Lo que usted escribe:</strong> Mensajes y conversaciones.');
    }

    #[Test]
    public function a_module_without_pieces_and_without_reserve_is_named_and_the_text_is_not_complete(): void
    {
        $assembly = $this->assemble(['forum', 'mystery']);

        $this->assertFalse($assembly->isComplete());
        $this->assertCount(1, $assembly->gaps);
        $this->assertSame('mystery', $assembly->gaps[0]->module);
        $this->assertSame(PolicyGapReason::NoText, $assembly->gaps[0]->reason);
        $this->assertFalse($assembly->gaps[0]->reserveUsed);
        $this->assertSame($assembly->gaps, $assembly->withoutText());
        $this->lacks($assembly->html, 'mystery');
    }

    #[Test]
    public function a_module_that_cannot_say_its_text_is_listed_and_its_reserve_stands_in(): void
    {
        $assembly = $this->assemble(unreadable: ['forum']);

        $this->assertFalse($assembly->isComplete());
        $this->assertSame('forum', $assembly->gaps[0]->module);
        $this->assertSame(PolicyGapReason::Unreadable, $assembly->gaps[0]->reason);
        $this->assertTrue($assembly->gaps[0]->reserveUsed);
        $this->assertSame('hook', $assembly->gaps[0]->cause);
        $this->assertSame([], $assembly->withoutText());
        $this->has($assembly->html, '<h3>Foro</h3>');
    }

    #[Test]
    public function a_module_that_declares_a_class_with_nothing_in_it_is_never_taken_for_described(): void
    {
        $assembly = $this->assemble(own: ['forum' => EmptyPieces::class]);

        $this->assertFalse($assembly->isComplete());
        $this->assertSame([], $assembly->ownTextModules);
        $this->assertSame(['forum'], $assembly->reserveModules);
        $this->assertSame('empty', $assembly->gaps[0]->cause);
        $this->has($assembly->html, '<h3>Foro</h3>');
    }

    #[Test]
    public function an_unreadable_module_without_a_reserve_leaves_nothing_in_its_place(): void
    {
        $assembly = $this->assemble(unreadable: ['mystery']);

        $this->assertFalse($assembly->isComplete());
        $this->assertFalse($assembly->gaps[0]->reserveUsed);
    }

    #[Test]
    public function a_module_that_did_not_load_is_listed_with_its_reserve_standing_in(): void
    {
        $assembly = $this->assemble(running: new ModulesNotRunningDTO([], ['surveys']));

        $this->assertFalse($assembly->isComplete());
        $this->assertSame(PolicyGapReason::NotLoaded, $assembly->gaps[0]->reason);
        $this->assertTrue($assembly->gaps[0]->reserveUsed);
        $this->has($assembly->html, '<h3>Encuestas</h3>');
    }

    #[Test]
    public function a_module_that_is_off_keeps_its_reserve_and_the_text_stays_complete(): void
    {
        $assembly = $this->assemble(running: new ModulesNotRunningDTO(['tournaments'], []));

        $this->assertTrue($assembly->isComplete());
        $this->assertSame(['tournaments'], $assembly->reserveModules);
        $this->has($this->plain($assembly), 'torneo');
    }

    #[Test]
    public function an_uninstalled_module_is_found_by_the_name_people_read(): void
    {
        $uninstalled = Mockery::mock(UninstalledModulesInterface::class);
        $uninstalled->shouldReceive('labels')->andReturn(['newsletter' => 'Boletín de novedades', 'mystery' => 'Cosa rara']);

        $assembly = $this->assemble(running: new ModulesNotRunningDTO(['Boletín de novedades', 'Cosa rara'], [], ['Boletín de novedades', 'Cosa rara']), uninstalled: $uninstalled);

        $this->assertSame(['newsletter'], $assembly->reserveModules);
        $this->assertSame(['mystery'], array_map(static fn ($gap): string => $gap->module, $assembly->gaps));
        $this->assertFalse($assembly->isComplete());
    }

    #[Test]
    public function an_uninstalled_module_that_cannot_be_read_is_not_taken_for_nothing(): void
    {
        $uninstalled = Mockery::mock(UninstalledModulesInterface::class);
        $uninstalled->shouldReceive('labels')->andThrow(new RuntimeException('no'));

        $assembly = $this->assemble(running: new ModulesNotRunningDTO(['Boletín'], [], ['Boletín']), uninstalled: $uninstalled);

        $this->assertFalse($assembly->isComplete());
        $this->assertSame('Boletín', $assembly->gaps[0]->module);
    }

    #[Test]
    public function installed_modules_that_cannot_be_read_never_look_complete(): void
    {
        $inactive = Mockery::mock(InactiveModulesInterface::class);
        $inactive->shouldReceive('read')->andThrow(new RuntimeException('no'));
        $this->app->forgetScopedInstances();
        $this->app->instance(InactiveModulesInterface::class, $inactive);

        $assembly = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertFalse($assembly->modulesRead);
        $this->assertFalse($assembly->isComplete());
    }

    #[Test]
    public function the_policy_is_always_in_spanish_and_the_language_of_the_site_is_left_as_it_was(): void
    {
        $spanish = $this->assemble(['forum'])->html;

        $this->app->setLocale('en');
        $this->app->forgetScopedInstances();
        $english = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertSame($spanish, $english->html);
        $this->assertSame('es', $english->language);
        $this->assertSame('en', $this->app->getLocale());
    }

    #[Test]
    public function it_is_assembled_once_per_request(): void
    {
        $assembler = $this->app->make(PrivacyPolicyAssemblerInterface::class);

        $this->assertSame($assembler->assemble(), $assembler->assemble());
    }

    #[Test]
    public function the_blocks_follow_the_order_of_the_core(): void
    {
        $assembly = $this->assemble(PolicyReserves::modules());
        preg_match_all('/<h3>(.*?)<\/h3>/', $assembly->html, $found);

        $this->assertSame([
            'Su cuenta en la web',
            'Inscripciones y reservas',
            'Socios',
            'Correo de avisos de quien organiza',
            'Mesas de juego y campañas',
            'Historial de inscripciones en mesas',
            'Resultados de torneos',
            'Correo de avisos de quien organiza un torneo',
            'Prevención de inscripciones repetidas',
            'Contactos de otras organizaciones',
            'Anuncios en otras plataformas',
            'Logros',
            'Portal de transparencia',
            'Propuestas',
            'Ventanas emergentes',
            'Convivencia y moderación',
            'Peticiones sobre sus datos',
            'Historial de roles y accesos de la administración',
            'Quién gestiona cada cosa',
            'Contabilidad',
            'Boletín',
            'Encuestas',
            'Mensajes de contacto',
            'Foro',
            'Moderación del foro',
            'Mensajes privados',
            'Fotografías',
            'Avisos y notificaciones',
            'Seguridad y registros',
            'Elección sobre las cookies',
            'Medición de uso',
        ], $found[1]);
    }

    #[Test]
    public function a_module_the_core_does_not_know_goes_last_in_every_section_in_a_stable_order(): void
    {
        $first = $this->assemble(['forum', 'memberships'], ['zeta-club' => OwnZetaPieces::class, 'alpha-club' => OwnAlphaPieces::class]);
        $html = $first->html;

        $this->assertSame(['alpha-club', 'zeta-club'], $first->ownTextModules);
        $this->assertGreaterThan(strpos($html, '<h3>Medición de uso</h3>'), strpos($html, '<h3>Club alfa</h3>'));
        $this->assertGreaterThan(strpos($html, '<h3>Club alfa</h3>'), strpos($html, '<h3>Club zeta</h3>'));
        $this->assertGreaterThan(strpos($html, 'Registro de Club alfa:'), strpos($html, 'Registro de Club zeta:'));
        $this->assertGreaterThan(strpos($html, 'Quien lleva Club alfa'), strpos($html, 'Quien lleva Club zeta'));
        $this->assertGreaterThan(strpos($html, 'Datos de socios:'), strpos($html, 'Datos de Club alfa:'));
        $this->assertGreaterThan(strpos($html, 'Datos de Club alfa:'), strpos($html, 'Datos de Club zeta:'));
        $this->assertGreaterThan(strpos($html, 'Datos de Club zeta:'), strpos($html, 'Lo que usted escribe:'), 'Their categories come before what is written, after the known ones');

        // Another order of arrival gives the same text
        $this->app->forgetInstance(PrivacyPolicyPiecesRegistryInterface::class);
        $second = $this->assemble(['memberships', 'forum'], ['alpha-club' => OwnAlphaPieces::class, 'zeta-club' => OwnZetaPieces::class]);

        $this->assertSame($html, $second->html);
    }

    #[Test]
    public function a_module_that_is_off_and_keeps_nothing_about_people_needs_no_text(): void
    {
        $assembly = $this->assembleWithOffModule('link-page', mayKeepData: false);

        $this->assertTrue($assembly->isComplete());
        $this->assertSame([], $assembly->gaps);
    }

    #[Test]
    public function a_module_that_is_off_and_may_keep_data_without_a_reserve_is_named(): void
    {
        $assembly = $this->assembleWithOffModule('mystery', mayKeepData: true);

        $this->assertFalse($assembly->isComplete());
        $this->assertSame('mystery', $assembly->gaps[0]->module);
        $this->assertSame(PolicyGapReason::NoText, $assembly->gaps[0]->reason);
    }

    private function assembleWithOffModule(string $name, bool $mayKeepData): PolicyAssemblyDTO
    {
        $module = new Module(
            id: ModuleId::generate(),
            name: new ModuleName($name),
            displayName: 'Off',
            description: 'Off',
            version: ModuleVersion::fromString('1.0.0'),
            author: 'Test',
            requirements: new ModuleRequirements(phpVersion: null, laravelVersion: null, requiredModules: [], requiredExtensions: []),
            status: ModuleStatus::Disabled,
            path: '/nowhere',
        );

        $repository = Mockery::mock(ModuleRepositoryInterface::class);
        $repository->shouldReceive('findByName')->andReturn($module);
        $uninstalled = Mockery::mock(UninstalledModulesInterface::class);
        $uninstalled->shouldReceive('labels')->andReturn([]);
        $uninstalled->shouldReceive('mayLeavePersonalData')->andReturn($mayKeepData);
        $this->app->instance(ModuleRepositoryInterface::class, $repository);

        return $this->assemble(running: new ModulesNotRunningDTO([$name], []), uninstalled: $uninstalled);
    }

    #[Test]
    public function a_module_that_did_not_load_keeps_the_pieces_it_declared_and_stays_listed(): void
    {
        $assembly = $this->assemble(own: ['forum' => OwnForumPieces::class], running: new ModulesNotRunningDTO([], ['forum']));

        $this->assertSame(PolicyGapReason::NotLoaded, $assembly->gaps[0]->reason);
        $this->assertFalse($assembly->gaps[0]->reserveUsed);
        $this->assertSame(['forum'], $assembly->ownTextModules);
        $this->assertSame([], $assembly->reserveModules);
        $this->has($assembly->html, 'Conversaciones del foro');
        $this->lacks($assembly->html, '<h3>Foro</h3>');
    }

    #[Test]
    public function two_uninstalled_modules_read_alike_are_both_named(): void
    {
        $uninstalled = Mockery::mock(UninstalledModulesInterface::class);
        $uninstalled->shouldReceive('labels')->andReturn(['first-club' => 'Club', 'second-club' => 'Club']);

        $assembly = $this->assemble(running: new ModulesNotRunningDTO(['Club'], [], ['Club']), uninstalled: $uninstalled);

        $this->assertSame(['first-club', 'second-club'], array_map(static fn ($gap): string => $gap->module, $assembly->gaps));
    }

    #[Test]
    public function every_reserve_is_valid_and_its_own(): void
    {
        $builder = new PiecesBuilder($this->app->make(Container::class));

        foreach (PolicyReserves::modules() as $module) {
            $class = PolicyReserves::classFor($module);
            $this->assertNotNull($class, $module);
            $pieces = $builder->build($module, [$class]);

            $this->assertSame($module, $pieces->module);
        }

        $this->assertNull(PolicyReserves::classFor('link-page'), 'It keeps nothing about people');
        $this->assertNull(PolicyReserves::classFor('activity-report'), 'It keeps nothing about people');
    }

    #[Test]
    public function no_reserve_says_what_the_core_says_for_every_site(): void
    {
        $assembly = $this->assemble(PolicyReserves::modules());

        $this->assertSame(1, substr_count($assembly->html, '<strong>Datos fiscales y contables:</strong>'));
    }
}
