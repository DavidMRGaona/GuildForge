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
 * apart from the changes listed here: the sentences that are no longer there, the sentences that take their
 * place and the reason, written whole. A sentence that disappears or appears without being listed fails the
 * test, and so does a listed one that does not happen, so the list is exactly what changes. Sentences are
 * compared without capitals and without the final stop, wherever they are in the text.
 */
final class PrivacyPolicyAssemblerReviewedTextTest extends TestCase
{
    /**
     * Reason => the sentences of the reviewed text that are gone and the ones that take their place.
     *
     * @var array<string, array{before: list<string>, after: list<string>}>
     */
    private const array CHANGES = [
        'El texto ya no dice "si el sitio tiene…": cada función solo aparece si el sitio la tiene, así que se quitan la introducción de las funciones y los comienzos condicionales.' => [
            'before' => [
                'algunos usos solo existen si el sitio tiene la función correspondiente, como los socios, el boletín, las encuestas, los torneos, las mesas de juego, las reservas, el foro, los mensajes privados, las cookies, los contactos de otras organizaciones o los anuncios en otras plataformas',
                'si el sitio tiene mesas de juego, el nombre, los apellidos, el correo, el teléfono y las notas de quien dirige una mesa o una campaña sin tener cuenta, para mostrar quién dirige y avisarle de lo que pasa en su mesa',
                'si el sitio tiene torneos o mesas de juego, cuando se inscribe desde la web guardamos una huella de su dirección ip y de su navegador que no permite recuperarlos, para detectar inscripciones repetidas',
                'si el sitio lleva un registro de contactos, el nombre, el cargo, el correo, el teléfono y las notas de quien atiende a la asociación en otras organizaciones, como tiendas, proveedores o instituciones, y lo hablado con su organización',
                'si el sitio tiene logros, las actividades en las que participa (con su papel y la fecha), los logros, los puntos y los retos que consigue, y los reconocimientos que da o recibe de otras personas, para calcular sus logros',
                'si el sitio tiene portal de transparencia, las solicitudes de documentación o información a la junta y su respuesta, las propuestas para el orden del día y su respuesta, y el nombre, el cargo y las fechas de quienes forman la junta',
                'si el sitio tiene ventanas emergentes, cuáles ha visto o cerrado, para no volver a mostrárselas en otro dispositivo',
                'si el sitio lleva la contabilidad de la asociación, sus anotaciones pueden incluir el nombre de quien paga o cobra, la identificación fiscal de quien emite una factura y el nombre de quien las hizo',
                'si el sitio tiene foro, también sus personajes, sus "me gusta", lo que sigue y hasta dónde ha leído, y lo que se decide al moderar',
            ],
            'after' => [
            ],
        ],
        'El bloque de inscripciones y reservas une lo que dice cada módulo, habla de "sus inscripciones" en plural y ya no lleva las frases del correo de quien organiza ni la de apuntarse sin cuenta tal como estaba.' => [
            'before' => [
                'los datos que le pedimos en el formulario (por ejemplo nombre, correo y teléfono), para gestionar su plaza en eventos, mesas, torneos y reservas, y comunicarnos con usted sobre ellos, además de las anotaciones internas que la asociación pueda hacer sobre su inscripción o su reserva',
                'quien organiza una actividad puede indicar un correo para recibir sus avisos',
                'en algunas actividades puede hacerlo sin cuenta',
                'sin ellos no podemos tramitar su inscripción o su reserva',
            ],
            'after' => [
                'los datos que le pedimos en el formulario (por ejemplo nombre, correo y teléfono), para gestionar su plaza en eventos, mesas y torneos y sus reservas, y comunicarnos con usted sobre ello, además de las anotaciones internas que la asociación pueda hacer sobre sus inscripciones o sus reservas',
                'en algunas actividades puede inscribirse sin cuenta',
                'sin ellos no podemos tramitar sus inscripciones o sus reservas',
            ],
        ],
        'El correo de avisos de quien organiza (eventos y torneos) y el historial de cambios de una inscripción en una mesa son usos propios de sus módulos, con su base legal y su plazo.' => [
            'before' => [
                'el historial de cambios de una inscripción en una mesa y el correo de avisos de quien organiza se guardan por interés legítimo (art',
                'el historial de cambios de cada inscripción en una mesa se borra 12 meses después de la mesa',
            ],
            'after' => [
                '§ correo de avisos de quien organiza',
                'el correo que quien organiza un evento indica para recibir los avisos de las inscripciones',
                'interés legítimo en que quien organiza reciba los avisos de su evento (art',
                'si no lo indica, no recibe esos avisos',
                'mientras el evento lo tenga indicado o hasta que pida que se quite',
                '§ historial de inscripciones en mesas',
                'los cambios de cada inscripción en una mesa y quién los hizo, para poder revisar qué pasó',
                'solo existe si alguien se inscribe en una mesa',
                '§ correo de avisos de quien organiza un torneo',
                'el correo que quien organiza un torneo indica para recibir sus avisos',
                'interés legítimo en que quien organiza reciba los avisos de su torneo (art',
                'mientras el torneo lo tenga indicado o hasta que pida que se quite',
            ],
        ],
        'Los resultados de un torneo son un uso propio del módulo de torneos.' => [
            'before' => [
                'en torneos, también los resultados que comunica o disputa',
            ],
            'after' => [
                '§ resultados de torneos',
                'los resultados que comunica o disputa en un torneo, para llevar las rondas y la clasificación',
                'sí, si juega en el torneo',
            ],
        ],
        'La frase de salir de las campañas la dice el módulo de mesas, una sola vez, en los derechos.' => [
            'before' => [
                'también sale de las campañas que no han terminado y se retira su solicitud pendiente',
            ],
            'after' => [
            ],
        ],
        'La ficha de socio bloqueada: quién puede leerla se dice en el plazo de conservación del módulo de socios.' => [
            'before' => [
                'solo puede consultarla la persona autorizada de la asociación y usted, si pide una copia de sus datos',
                'deja de aparecer y de usarse, y solo puede consultarla la persona autorizada, para ponerla a disposición de jueces y tribunales, del ministerio fiscal o de las administraciones públicas competentes para exigir posibles responsabilidades derivadas del tratamiento',
            ],
            'after' => [
                'deja de aparecer y de usarse, y solo puede consultarla la persona autorizada de la asociación, para ponerla a disposición de jueces y tribunales, del ministerio fiscal o de las administraciones públicas competentes para exigir posibles responsabilidades derivadas del tratamiento, y usted, si pide una copia de sus datos',
            ],
        ],
        'El final de la huella de inscripción repetida se une según los módulos que haya.' => [
            'before' => [
                'se borra cuando empieza el torneo o termina la mesa',
            ],
            'after' => [
                'se borra cuando termina la mesa o empieza el torneo',
            ],
        ],
        'Los anuncios en otras plataformas enumeran lo que anuncian y dicen una sola vez cómo es el extracto.' => [
            'before' => [
                'en las encuestas y los temas del foro el extracto es de lo que se ha escrito, sin el nombre de quien lo escribe',
                'lo enviado a una plataforma no se puede retirar desde la web:',
            ],
            'after' => [
                'el extracto de lo que escribe una persona no lleva el nombre de quien lo escribe',
                'lo enviado a una plataforma no se puede retirar desde la web, hay que borrarlo en esa plataforma',
            ],
        ],
        'Las ventanas emergentes son un uso propio del módulo de anuncios, aparte de las propuestas.' => [
            'before' => [
                '6.1.b) para las propuestas e interés legítimo en informar de quién forma la junta (art',
                '§ propuestas y ventanas emergentes',
                '6.1.b rgpd) para las propuestas e interés legítimo en no molestarle con lo ya visto (art',
                '6.1.f) para las ventanas',
                'las ventanas vistas, mientras exista la cuenta',
                'logros, solicitudes y propuestas al portal de transparencia y ventanas emergentes vistas:',
            ],
            'after' => [
                '6.1.b) para las propuestas e interés legítimo en informar de quién forma la junta y en saber quién respondió cada cosa (art',
                '§ ventanas emergentes',
                'qué ventanas emergentes ha visto o cerrado, y cuándo, para no volver a mostrárselas en otro dispositivo',
                'registro de ventanas emergentes vistas:',
            ],
        ],
        'La moderación del foro es un uso del foro, y la convivencia del core habla solo de mensajes privados.' => [
            'before' => [
                'las denuncias de mensajes privados o del foro, con su motivo y una nota (en los mensajes privados, también una copia del mensaje y de los cercanos), las retiradas temporales de la mensajería o del foro y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones',
                'las denuncias del foro cuentan desde que se resuelven y las suspensiones desde que terminan',
                'historial de roles, accesos de la administración como otra cuenta y registro de la moderación del foro:',
                'las denuncias del foro, desde que se resuelven, y las suspensiones, desde que terminan',
            ],
            'after' => [
                'las denuncias de mensajes privados, con su motivo y una nota (y también una copia del mensaje y de los cercanos), las retiradas temporales de la mensajería y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones',
                '§ moderación del foro',
                'las denuncias del foro, con su motivo y una nota, las suspensiones temporales y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones',
                'las denuncias cuentan desde que se resuelven y las suspensiones desde que terminan',
                'historial de roles y accesos de la administración como otra cuenta:',
            ],
        ],
        '"Quién gestiona cada cosa" enumera las cosas según los módulos que haya.' => [
            'before' => [
                'quién creó o cambió cada cosa que se gestiona en la web, como el inventario, los contactos, los eventos, los torneos o las encuestas, para saber quién hizo cada cambio',
            ],
            'after' => [
                'quién creó o cambió cada cosa que se gestiona en la web, como los eventos, los torneos, los contactos, las encuestas o el inventario, para saber quién hizo cada cambio',
            ],
        ],
        'La contabilidad es un uso propio del módulo de tesorería.' => [
            'before' => [
                'la contabilidad se lleva por obligación legal (art',
                '6.1.c)',
                'la contabilidad es distinta:',
                'sus anotaciones se conservan lo que obliga la ley, aunque se anonimice la cuenta, y siguen llevando el nombre de quien paga o cobra',
            ],
            'after' => [
                '§ contabilidad',
                'las anotaciones de la contabilidad de la asociación, que pueden incluir el nombre de quien paga o cobra, la identificación fiscal de quien emite una factura, el nombre de quien las hizo y el texto de los movimientos del banco',
                'cumplimiento de obligaciones legales (art',
                '6.1.c rgpd):',
                'no siempre',
                'se anota cuando hace falta para justificar el movimiento',
                'lo que obliga la ley, aunque se anonimice la cuenta:',
                'las anotaciones siguen llevando el nombre de quien paga o cobra',
            ],
        ],
        'El foro y los mensajes privados se separan, para que ningún título nombre algo que el sitio no tiene.' => [
            'before' => [
                '6.1.f rgpd), también para las denuncias de mensajes privados',
                '§ foro y mensajes privados',
                'lo que usted escribe y publica, para que pueda participar y hablar con otras personas del sitio',
                'los mensajes que usted borra en el foro se vacían a los 30 días, y en los mensajes privados pierden el texto al momento',
                'al anonimizarla, lo que publicó en el foro se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas, y sus mensajes privados pierden el texto',
            ],
            'after' => [
                'lo que usted escribe y publica en el foro, sus personajes, sus "me gusta", lo que sigue y hasta dónde ha leído, y lo que se decide al moderar, para que pueda participar y hablar con otras personas del sitio',
                'al anonimizarla, lo que publicó se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas',
                '§ mensajes privados',
                'lo que usted escribe en una conversación, para que pueda hablar con otras personas del sitio',
                'los mensajes privados que usted borra pierden el texto al momento',
                'al anonimizarla, sus mensajes privados pierden el texto',
            ],
        ],
        'Los avisos que no se pueden desactivar se enumeran según los módulos que haya.' => [
            'before' => [
                'los avisos sobre su cuenta y sobre lo que usted ha solicitado o le afecta directamente (inscripciones, reservas, cuotas, suspensiones del foro o la fecha elegida en una encuesta), sí',
            ],
            'after' => [
                'los avisos sobre su cuenta y sobre lo que usted ha solicitado o le afecta directamente (cuotas, inscripciones, reservas, la fecha elegida en una encuesta y suspensiones del foro), sí',
            ],
        ],
        'La elección sobre las cookies es un uso propio del módulo de cookies, y la medición de uso es un bloque del core con otro título.' => [
            'before' => [
                '§ cookies y medición de uso',
                'puede rechazar las cookies que no sean necesarias, y si su navegador pide no ser rastreado (do not track o global privacy control), no medimos nada',
                'dirección ip, tipo de navegador, huellas de la ip y del navegador que no permiten recuperarlos, sesiones, páginas visitadas y búsquedas, su elección sobre las cookies y sus preferencias de avisos (véase nuestra política de cookies)',
            ],
            'after' => [
                '§ elección sobre las cookies',
                '§ medición de uso',
                'dirección ip, tipo de navegador, huellas de la ip y del navegador que no permiten recuperarlos, sesiones, páginas visitadas, búsquedas, su elección sobre las cookies y sus preferencias de avisos (véase nuestra política de cookies)',
            ],
        ],
        'Las categorías recogen lo que pone cada módulo: el número de socio, el teléfono y la dirección van a las categorías de socios, y los contactos de otras organizaciones a las suyas.' => [
            'before' => [
                'nombre, apellidos, nombre público y número de socio',
                'correo electrónico, teléfono y dirección postal, también los de las personas de contacto de otras organizaciones',
            ],
            'after' => [
                'nombre, apellidos y nombre público',
                'correo electrónico y teléfono',
                'número de socio, teléfono, dirección postal, fecha de nacimiento, tipo de socio, fechas de alta y baja, y cuotas',
                'datos de contacto de otras organizaciones:',
                'cargo, correo electrónico, teléfono y notas de las personas de contacto de otras organizaciones',
            ],
        ],
        'Cada módulo escribe su línea de plazos con su etiqueta, y las listas siguen el orden del core.' => [
            'before' => [
                'conversaciones de mensajes privados ligadas a una actividad:',
            ],
            'after' => [
                'conversaciones de mensajes privados ligadas a una mesa o a una campaña:',
                'registro de logros:',
                'registro de solicitudes y propuestas al portal de transparencia:',
                'datos de inscripciones, reservas y respuestas a encuestas de quien tiene cuenta:',
            ],
        ],
        'Destinatarios y transferencias son líneas de cada módulo.' => [
            'before' => [
                'alojamiento y servidores, envío de correo, almacenamiento de imágenes, medición de uso (si la asociación la tiene activada) y, si está suscrito, envío del boletín',
                'si participa en un torneo, cualquiera puede ver su nombre en la lista de inscritos (si el torneo la muestra), en las rondas con sus resultados y en la clasificación',
                'si dirige una mesa, cualquiera puede ver su nombre, salvo que elija no mostrarlo',
                'lo mismo ocurre con los servicios de contenido incrustado en el foro y, si la asociación los usa, con las plataformas de anuncios, que pueden tratar lo que se anuncia, incluido el nombre público del autor de un artículo',
            ],
            'after' => [
                'alojamiento y servidores, envío de correo, almacenamiento de imágenes, medición de uso (si la asociación la tiene activada) y envío del boletín (si está suscrito)',
                'cualquier persona, que puede ver su nombre si dirige una mesa, salvo que elija no mostrarlo',
                'cualquier persona, que puede ver su nombre si participa en un torneo, en la lista de inscritos (si el torneo la muestra), en las rondas con sus resultados y en la clasificación',
                'las plataformas de anuncios, si la asociación las usa, también pueden tratar lo que se anuncia, incluido el nombre público del autor de un artículo, fuera del espacio económico europeo',
                'no las contrata la asociación y se rigen por sus propias políticas de privacidad',
                'los servicios de contenido incrustado en el foro también pueden tratar datos fuera del espacio económico europeo',
            ],
        ],
        'La baja de la cuenta pone lo que dice cada módulo en frases propias.' => [
            'before' => [
                'al darse de baja se borra la copia de datos que tuviera y se cancelan sus plazas en eventos, mesas y torneos que no han empezado',
            ],
            'after' => [
                'darse de baja de la cuenta no es la baja como socio:',
            ],
        ],
        'Los logros dicen que se guarda el historial de lo que se concede o se retira, con el motivo que escribe el equipo.' => [
            'before' => [
            ],
            'after' => [
                'las actividades en las que participa (con su papel y la fecha), los logros, los puntos y los retos que consigue, y los reconocimientos que da o recibe de otras personas, y el historial de lo que se concede o se retira, con el motivo que escribe el equipo, para calcular sus logros',
                'al anonimizarla se borran, y del historial queda solo qué se concedió o se retiró, sin su nombre ni el motivo',
            ],
        ],
        'El portal de transparencia dice también la base de saber quién respondió cada cosa.' => [
            'before' => [
            ],
            'after' => [
                '6.1.f) para los cargos y las respuestas',
            ],
        ],
        'La medición de uso no nombra una función que el sitio puede no tener: en vez de "crear un hilo" dice "publicar algo".' => [
            'before' => [
                'si la asociación mide el uso del sitio, medimos las páginas que visita y algunas acciones, como crear un hilo o apuntarse a una actividad, sin su nombre, su correo ni nada de lo que escribe, salvo lo que busca en el buscador del sitio:',
            ],
            'after' => [
                'si la asociación mide el uso del sitio, medimos las páginas que visita y algunas acciones, como apuntarse a una actividad o publicar algo, sin su nombre, su correo ni nada de lo que escribe, salvo lo que busca en el buscador del sitio:',
            ],
        ],
        'Retoques de redacción: se quitan coletillas y se corrigen concordancias.' => [
            'before' => [
                'mensajes, publicaciones y respuestas a encuestas',
            ],
            'after' => [
                'mensajes, respuestas a encuestas y publicaciones',
                'las denuncias, desde que se resuelven, y las suspensiones, desde que terminan',
            ],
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

        $gone = array_values(array_unique(array_filter($reviewed, static fn (string $sentence): bool => ! in_array($sentence, $assembled, true) && ! str_contains(' || '.implode(' || ', $assembled).' || ', $sentence))));
        $new = array_values(array_unique(array_filter($assembled, static fn (string $sentence): bool => ! in_array($sentence, $reviewed, true) && ! str_contains(' || '.implode(' || ', $reviewed).' || ', $sentence))));

        $before = [];
        $after = [];

        foreach (self::CHANGES as $change) {
            array_push($before, ...$change['before']);
            array_push($after, ...$change['after']);
        }

        $this->assertEqualsCanonicalizing(array_values(array_unique($before)), $gone, 'Sentences of the reviewed text that are gone: left, listed ones that do not happen, right, those not listed');
        $this->assertEqualsCanonicalizing(array_values(array_unique($after)), $new, 'Sentences that are new: left, listed ones that do not happen, right, those not listed');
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
