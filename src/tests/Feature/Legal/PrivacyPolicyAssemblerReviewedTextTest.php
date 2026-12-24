<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use App\Infrastructure\Legal\Reserves\PolicyReserves;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * With every module, the assembled privacy policy says what the one reviewed in core#1061 says (core#1285),
 * apart from the changes listed here, each with its reason. A sentence that disappears or appears without
 * being listed fails the test, and so does a listed one that no longer happens, so the list never goes stale.
 * Sentences are compared without capitals, without the final stop and wherever they are in the text.
 */
final class PrivacyPolicyAssemblerReviewedTextTest extends TestCase
{
    /**
     * Sentences of the reviewed text that the assembled text does not have as they were: reason => beginnings.
     *
     * @var array<string, list<string>>
     */
    private const array REMOVED = [
        'The text no longer says «if the site has…»: each function appears only when the site has it, so the introduction of the functions and the conditional beginnings go' => [
            'algunos usos solo existen si el sitio tiene la f',
            'si el sitio tiene mesas de juego, el nombre, los',
            'si el sitio lleva un registro de contactos, el n',
            'si el sitio tiene logros, las actividades en las',
            'si el sitio tiene portal de transparencia, las s',
            'si el sitio tiene ventanas emergentes, cuáles ha',
            'si el sitio tiene foro, también sus personajes, ',
        ],
        'The shared block of registrations and bookings joins what the modules say in module order, in the plural, and no longer carries the sentences of the organizer\'s address and of the places a person may sign up to without an account' => [
            'los datos que le pedimos en el formulario (por e',
            'sin ellos no podemos tramitar su inscripción o s',
            'en algunas actividades puede hacerlo sin cuenta',
        ],
        'The address organizers give for their notices and the history of changes of a table registration are uses of their own modules' => [
            'quien organiza una actividad puede indicar un co',
            'el historial de cambios de una inscripción en un',
            'el historial de cambios de cada inscripción en u',
        ],
        'The results of a tournament are a use of their own in the tournaments module' => [
            'en torneos, también los resultados que comunica ',
        ],
        'The sentence about leaving campaigns is said by the game tables module, once, in the rights' => [
            'también sale de las campañas que no han terminad',
        ],
        'The membership record says who can read a blocked record in its retention line' => [
            'solo puede consultarla la persona autorizada de ',
            'deja de aparecer y de usarse, y solo puede consu',
        ],
        'The end of the registration fingerprint is joined from the modules in module order' => [
            'si el sitio tiene torneos o mesas de juego, cuan',
            'se borra cuando empieza el torneo o termina la m',
        ],
        'The announcements to other platforms list what they announce in module order and say the excerpt rule once' => [
            'si la asociación lo ha activado, puede enviar un',
            'en las encuestas y los temas del foro el extract',
            'lo enviado a una plataforma no se puede retirar ',
        ],
        'The pop-up windows are a use of their own of the announcements module, apart from the proposals' => [
            '§ propuestas y ventanas emergentes',
            '6.1.b rgpd) para las propuestas e interés legíti',
            '6.1.f) para las ventanas',
            'las ventanas vistas, mientras exista la cuenta',
            'si el sitio tiene ventanas emergentes, cuáles ha',
        ],
        'The forum moderation is a use of the forum, and the coexistence block of the core speaks only of private messages' => [
            'las denuncias de mensajes privados o del foro, c',
            'las denuncias del foro cuentan desde que se resu',
            'las denuncias del foro, desde que se resuelven, ',
            'historial de roles, accesos de la administración',
        ],
        'Who manages what lists the things in module order' => [
            'quién creó o cambió cada cosa que se gestiona en',
        ],
        'The accounting is a use of its own of the treasury module' => [
            'si el sitio lleva la contabilidad de la asociaci',
            'la contabilidad se lleva por obligación legal (a',
            '6.1.c)',
            'la contabilidad es distinta:',
            'sus anotaciones se conservan lo que obliga la le',
        ],
        'The forum and the private messages are told apart, so no title names what the site lacks' => [
            '§ foro y mensajes privados',
            'lo que usted escribe y publica, para que pueda p',
            'los mensajes que usted borra en el foro se vacía',
            'al anonimizarla, lo que publicó en el foro se co',
        ],
        'The notices that cannot be turned off are listed in module order' => [
            'los avisos sobre su cuenta y sobre lo que usted ',
        ],
        'The cookie consent is a use of its own, and the measurement of use is a block of the core' => [
            '§ cookies y medición de uso',
            'puede rechazar las cookies que no sean necesaria',
        ],
        'The categories take what each module puts in its own: the member number and the contacts of other organizations, and the notes are listed in module order' => [
            'nombre, apellidos, nombre público y número de so',
            'correo electrónico, teléfono y dirección postal,',
            'notas internas sobre su ficha de socio, sus insc',
        ],
        'The retention lines are written by each module with its own label, and lists follow module order' => [
            'logros, solicitudes y propuestas al portal de tr',
            'inscripciones, reservas y respuestas a encuestas',
            'conversaciones de mensajes privados ligadas a un',
            'alojamiento y servidores, envío de correo, almac',
        ],
        'Recipients and transfers are lines of each module, in module order' => [
            'si participa en un torneo, cualquiera puede ver ',
            'si dirige una mesa, cualquiera puede ver su nomb',
            'lo mismo ocurre con los servicios de contenido i',
        ],
        'The leaving of an account puts what each module says in its own sentence' => [
            'al darse de baja se borra la copia de datos que ',
        ],
    ];

    /**
     * Sentences of the assembled text that the reviewed one did not have: reason => beginnings.
     *
     * @var array<string, list<string>>
     */
    private const array ADDED = [
        'The shared block of registrations and bookings joins what the modules say in module order, in the plural, and no longer carries the sentences of the organizer\'s address and of the places a person may sign up to without an account' => [
            'los datos que le pedimos en el formulario (por e',
            'sin ellos no podemos tramitar sus inscripciones ',
            'en algunas actividades puede inscribirse sin cue',
        ],
        'The address organizers give for their notices and the history of changes of a table registration are uses of their own modules' => [
            '§ correo de avisos de quien organiza',
            'el correo que quien organiza un evento indica pa',
            'interés legítimo en que quien organiza reciba lo',
            'si no lo indica, no recibe esos avisos',
            '§ historial de inscripciones en mesas',
            'los cambios de cada inscripción en una mesa y qu',
            'solo existe si alguien se inscribe en una mesa',
        ],
        'The results of a tournament are a use of their own in the tournaments module' => [
            '§ resultados de torneos',
            'los resultados que comunica o disputa en un torn',
            'sí, si juega en el torneo',
        ],
        'The membership record says who can read a blocked record in its retention line' => [
            'deja de aparecer y de usarse, y solo puede consu',
        ],
        'The end of the registration fingerprint is joined from the modules in module order' => [
            'se borra cuando termina la mesa o empieza el tor',
        ],
        'The announcements to other platforms list what they announce in module order and say the excerpt rule once' => [
            'si la asociación lo ha activado, puede enviar un',
            'el extracto de lo que escribe una persona no lle',
            'lo enviado a una plataforma no se puede retirar ',
        ],
        'The pop-up windows are a use of their own of the announcements module, apart from the proposals' => [
            '§ ventanas emergentes',
            'cuáles de las ventanas emergentes ha visto o cer',
            'registro de ventanas emergentes vistas:',
        ],
        'The forum moderation is a use of the forum, and the coexistence block of the core speaks only of private messages' => [
            '§ moderación del foro',
            'las denuncias del foro, con su motivo y una nota',
            'las denuncias cuentan desde que se resuelven y l',
            'las denuncias de mensajes privados, con su motiv',
            'historial de roles y accesos de la administració',
            'las denuncias, desde que se resuelven, y las sus',
            'los servicios de contenido incrustado en el foro',
        ],
        'Who manages what lists the things in module order' => [
            'quién creó o cambió cada cosa que se gestiona en',
        ],
        'The accounting is a use of its own of the treasury module' => [
            '§ contabilidad',
            'las anotaciones de la contabilidad de la asociac',
            'cumplimiento de obligaciones legales (art',
            '6.1.c rgpd):',
            'sí para quien paga o cobra algo de la asociación',
            'lo que obliga la ley, aunque se anonimice la cue',
            'las anotaciones siguen llevando el nombre de qui',
        ],
        'The forum and the private messages are told apart, so no title names what the site lacks' => [
            'lo que usted escribe y publica en el foro, sus p',
            'al anonimizarla, lo que publicó se conserva sin ',
            '§ mensajes privados',
            'lo que usted escribe en una conversación, para q',
            'los mensajes privados que usted borra pierden el',
            'al anonimizarla, sus mensajes privados pierden e',
        ],
        'The notices that cannot be turned off are listed in module order' => [
            'los avisos sobre su cuenta y sobre lo que usted ',
        ],
        'The cookie consent is a use of its own, and the measurement of use is a block of the core' => [
            '§ elección sobre las cookies',
            '§ medición de uso',
        ],
        'The categories take what each module puts in its own: the member number and the contacts of other organizations, and the notes are listed in module order' => [
            'nombre, apellidos y nombre público',
            'datos de contacto de otras organizaciones:',
            'cargo, correo electrónico, teléfono y notas de l',
            'número de socio, fecha de nacimiento, tipo de so',
            'notas internas sobre sus inscripciones, su ficha',
        ],
        'The retention lines are written by each module with its own label, and lists follow module order' => [
            'registro de logros:',
            'conversaciones de mensajes privados ligadas a un',
            'registro de solicitudes y propuestas al portal d',
            'datos de inscripciones, respuestas a encuestas y',
            'historial de roles y accesos de la administració',
            'alojamiento y servidores, envío de correo, almac',
        ],
        'Recipients and transfers are lines of each module, in module order' => [
            'cualquier persona, que puede ver su nombre si di',
            'cualquier persona, que puede ver su nombre si pa',
            'las plataformas de anuncios, si la asociación la',
            'no las contrata la asociación y se rigen por sus',
            'los servicios de contenido incrustado en el foro',
        ],
        'The leaving of an account puts what each module says in its own sentence' => [
            'darse de baja de la cuenta no es la baja como so',
        ],
    ];

    #[Test]
    public function with_every_module_the_policy_says_what_was_reviewed_apart_from_the_listed_changes(): void
    {
        $registry = $this->app->make(PrivacyPolicyPiecesRegistryInterface::class);

        foreach (PolicyReserves::modules() as $module) {
            $registry->markUndeclared($module);
        }

        $inactive = Mockery::mock(InactiveModulesInterface::class);
        $inactive->shouldReceive('read')->andReturn(new ModulesNotRunningDTO([], []));
        $this->app->forgetScopedInstances();
        $this->app->instance(InactiveModulesInterface::class, $inactive);

        $assembled = $this->sentences($this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble()->html);
        $reviewed = $this->sentences(PrivacyPolicyTemplate::content());

        $this->compare('removed', $reviewed, implode(' || ', $assembled), self::REMOVED);
        $this->compare('added', $assembled, implode(' || ', $reviewed), self::ADDED);
    }

    /**
     * @param  list<string>  $sentences
     * @param  array<string, list<string>>  $allowed
     */
    private function compare(string $what, array $sentences, string $other, array $allowed): void
    {
        $unexplained = [];
        $matched = [];

        foreach ($sentences as $sentence) {
            if (str_contains($other, $sentence)) {
                continue;
            }

            $explained = false;

            foreach ($allowed as $beginnings) {
                foreach ($beginnings as $beginning) {
                    if (str_starts_with($sentence, $beginning)) {
                        $matched[$beginning] = true;
                        $explained = true;
                    }
                }
            }

            if (! $explained) {
                $unexplained[] = $sentence;
            }
        }

        $this->assertSame([], $unexplained, "Sentences {$what} without a reason listed");

        $stale = [];

        foreach ($allowed as $beginnings) {
            foreach ($beginnings as $beginning) {
                if (! isset($matched[$beginning])) {
                    $stale[] = $beginning;
                }
            }
        }

        $this->assertSame([], $stale, "Listed changes ({$what}) that do not happen any more");
    }

    /**
     * @return list<string>
     */
    private function sentences(string $html): array
    {
        $text = (string) preg_replace('/<h[23]>/', "\n§ ", $html);
        $text = (string) preg_replace('/<\/li>|<\/p>|<\/h[23]>/', "\n", $text);
        $text = html_entity_decode(strip_tags($text));
        $sentences = [];

        foreach (explode("\n", $text) as $line) {
            foreach (preg_split('/(?<=[.;:])\s+/u', trim($line)) ?: [] as $sentence) {
                $sentence = mb_strtolower(rtrim(trim($sentence), '. '));

                if (mb_strlen($sentence) > 3) {
                    $sentences[] = $sentence;
                }
            }
        }

        return $sentences;
    }
}
