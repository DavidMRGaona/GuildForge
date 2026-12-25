<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use App\Infrastructure\Legal\Reserves\PolicyReserves;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * With every module, the assembled privacy policy says what the one reviewed in core#1061 says (core#1285),
 * apart from the changes listed here: what is gone, what takes its place and the reason. Every sentence is
 * compared with the block it is in and the label in front of it («Boletín > Base legal > su consentimiento…»),
 * whole, without capitals or the final stop, and with no minimum length, so a sentence that moves to another
 * block or field, or says «No» where it said «Sí», is a change. A change that is not listed fails the test, and
 * so does a listed one that does not happen: the list is exactly what changes.
 */
final class PrivacyPolicyAssemblerReviewedTextTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * Reason => the units of the reviewed text that are gone and the ones that take their place.
     *
     * @var array<string, array{before: list<string>, after: list<string>}>
     */
    private const array CHANGES = [
        'La tesorería dice el texto aprobado en la issue de ese módulo (sin número de años): sus dos usos, sus plazos, quién recibe la relación de gastos y qué pasa con lo que cada persona hizo en las cuentas (core#1316).' => [
            'before' => [
            ],
            'after' => [
                'Contabilidad > Datos y finalidad > el nombre de proveedores y de quien paga o cobra, la identificación fiscal de quien emite una factura, los justificantes, las notas y el texto de los movimientos del banco, para llevar las cuentas de la asociación y justificar las subvenciones',
                'Contabilidad > Datos y finalidad > los números de cuenta y de tarjeta de esos movimientos se guardan tapados',
                'Contabilidad > Base legal > cumplimiento de obligaciones legales (art. 6.1.c rgpd), como llevar la contabilidad (art. 14 de la ley orgánica 1/2002) y justificar las subvenciones (ley 38/2003)',
                'Contabilidad > Obligatorio > solo los datos que hacen falta para justificar un cobro o un pago',
                'Quién lleva las cuentas > Datos y finalidad > quién apuntó, cambió, comprobó, cerró o aprobó cada cosa en las cuentas, y cuándo, para saber quién hizo cada una',
                'Quién lleva las cuentas > Base legal > interés legítimo de la asociación en el control de sus cuentas (art. 6.1.f rgpd)',
                'Quién lleva las cuentas > Obligatorio > sí, para quien lleva las cuentas',
                'Quién lleva las cuentas > Conservación > mientras se conserven las cuentas',
                '6. Categorías de datos personales > Datos de las cuentas > nombre e identificación fiscal de proveedores y de quien paga o cobra, justificantes y textos de los movimientos del banco',
                '8. Destinatarios de los datos >  > alojamiento y servidores, envío de correo, almacenamiento de imágenes, medición de uso, almacenamiento de justificantes y envío del boletín (si está suscrito)',
                '8. Destinatarios de los datos >  > las entidades que conceden una subvención, que reciben la relación de gastos con el nombre y la identificación fiscal de los proveedores, y los justificantes que pidan',
                '9. Transferencias internacionales >  > algunos proveedores que usamos pueden tratar datos fuera del espacio económico europeo (alojamiento de imágenes, envío de correo, almacenamiento de justificantes y envío del boletín)',
                '10. Derechos del interesado >  > las cuentas de la asociación no cambian, pero lo que usted hizo en ellas deja de llevar su nombre',
                '10. Derechos del interesado >  > si algún texto le nombra, la asociación lo revisa y decide si puede quitarlo',
            ],
        ],
        'El texto ya no dice "si el sitio tiene…": cada función solo aparece si el sitio la tiene, así que se quitan la introducción de las funciones y los comienzos condicionales.' => [
            'before' => [
                '5. Para qué usamos sus datos >  > algunos usos solo existen si el sitio tiene la función correspondiente, como los socios, el boletín, las encuestas, los torneos, las mesas de juego, las reservas, el foro, los mensajes privados, las cookies, los contactos de otras organizaciones o los anuncios en otras plataformas',
                'Mesas de juego y campañas > Datos y finalidad > si el sitio tiene mesas de juego, el nombre, los apellidos, el correo, el teléfono y las notas de quien dirige una mesa o una campaña sin tener cuenta, para mostrar quién dirige y avisarle de lo que pasa en su mesa',
                'Prevención de inscripciones repetidas > Datos y finalidad > si el sitio tiene torneos o mesas de juego, cuando se inscribe desde la web guardamos una huella de su dirección ip y de su navegador que no permite recuperarlos, para detectar inscripciones repetidas',
                'Contactos de otras organizaciones > Datos y finalidad > si el sitio lleva un registro de contactos, el nombre, el cargo, el correo, el teléfono y las notas de quien atiende a la asociación en otras organizaciones, como tiendas, proveedores o instituciones, y lo hablado con su organización',
                'Logros > Datos y finalidad > si el sitio tiene logros, las actividades en las que participa (con su papel y la fecha), los logros, los puntos y los retos que consigue, y los reconocimientos que da o recibe de otras personas, para calcular sus logros',
                'Portal de transparencia > Datos y finalidad > si el sitio tiene portal de transparencia, las solicitudes de documentación o información a la junta y su respuesta, las propuestas para el orden del día y su respuesta, y el nombre, el cargo y las fechas de quienes forman la junta',
                'Propuestas y ventanas emergentes > Datos y finalidad > si el sitio tiene ventanas emergentes, cuáles ha visto o cerrado, para no volver a mostrárselas en otro dispositivo',
                'Quién gestiona cada cosa > Datos y finalidad > si el sitio lleva la contabilidad de la asociación, sus anotaciones pueden incluir el nombre de quien paga o cobra, la identificación fiscal de quien emite una factura y el nombre de quien las hizo',
                'Foro y mensajes privados > Datos y finalidad > si el sitio tiene foro, también sus personajes, sus "me gusta", lo que sigue y hasta dónde ha leído, y lo que se decide al moderar',
            ],
            'after' => [
            ],
        ],
        'El bloque de inscripciones y reservas une lo que dice cada módulo, habla de "sus inscripciones" en plural y ya no lleva la frase del correo de quien organiza, y la de apuntarse sin cuenta se reescribe.' => [
            'before' => [
                'Inscripciones y reservas > Datos y finalidad > los datos que le pedimos en el formulario (por ejemplo nombre, correo y teléfono), para gestionar su plaza en eventos, mesas, torneos y reservas, y comunicarnos con usted sobre ellos, además de las anotaciones internas que la asociación pueda hacer sobre su inscripción o su reserva',
                'Inscripciones y reservas > Datos y finalidad > quien organiza una actividad puede indicar un correo para recibir sus avisos',
                'Inscripciones y reservas > Datos y finalidad > en algunas actividades puede hacerlo sin cuenta',
                'Inscripciones y reservas > Obligatorio > sin ellos no podemos tramitar su inscripción o su reserva',
            ],
            'after' => [
                'Inscripciones y reservas > Datos y finalidad > los datos que le pedimos en el formulario (por ejemplo nombre, correo y teléfono), para gestionar su plaza en eventos, mesas y torneos y sus reservas, y comunicarnos con usted sobre ello, además de las anotaciones internas que la asociación pueda hacer sobre sus inscripciones o sus reservas',
                'Inscripciones y reservas > Datos y finalidad > en algunas actividades puede inscribirse sin cuenta',
                'Inscripciones y reservas > Obligatorio > sin ellos no podemos tramitar sus inscripciones o sus reservas',
            ],
        ],
        'El correo de avisos de quien organiza (eventos y torneos) y el historial de cambios de una inscripción en una mesa son usos propios de sus módulos, con su base legal y su plazo.' => [
            'before' => [
                'Inscripciones y reservas > Base legal > el historial de cambios de una inscripción en una mesa y el correo de avisos de quien organiza se guardan por interés legítimo (art. 6.1.f)',
                'Mesas de juego y campañas > Conservación > el historial de cambios de cada inscripción en una mesa se borra 12 meses después de la mesa',
            ],
            'after' => [
                'Correo de avisos de quien organiza > Datos y finalidad > el correo que quien organiza un evento indica para recibir los avisos de las inscripciones',
                'Correo de avisos de quien organiza > Base legal > interés legítimo en que quien organiza reciba los avisos de su evento (art. 6.1.f rgpd)',
                'Correo de avisos de quien organiza > Obligatorio > si no lo indica, no recibe esos avisos',
                'Correo de avisos de quien organiza > Conservación > mientras el evento lo tenga indicado o hasta que pida que se quite',
                'Historial de inscripciones en mesas > Datos y finalidad > los cambios de cada inscripción en una mesa y quién los hizo, para poder revisar qué pasó',
                'Historial de inscripciones en mesas > Obligatorio > solo existe si alguien se inscribe en una mesa',
                'Correo de avisos de quien organiza un torneo > Datos y finalidad > el correo que quien organiza un torneo indica para recibir sus avisos',
                'Correo de avisos de quien organiza un torneo > Base legal > interés legítimo en que quien organiza reciba los avisos de su torneo (art. 6.1.f rgpd)',
                'Correo de avisos de quien organiza un torneo > Obligatorio > si no lo indica, no recibe esos avisos',
                'Correo de avisos de quien organiza un torneo > Conservación > mientras el torneo lo tenga indicado o hasta que pida que se quite',
            ],
        ],
        'Los resultados de un torneo son un uso propio del módulo de torneos.' => [
            'before' => [
                'Inscripciones y reservas > Datos y finalidad > en torneos, también los resultados que comunica o disputa',
            ],
            'after' => [
                'Resultados de torneos > Datos y finalidad > los resultados que comunica o disputa en un torneo, para llevar las rondas y la clasificación',
                'Resultados de torneos > Obligatorio > sí, si juega en el torneo',
            ],
        ],
        'La frase de salir de las campañas la dice el módulo de mesas, una sola vez, en los derechos.' => [
            'before' => [
                'Inscripciones y reservas > Datos y finalidad > también sale de las campañas que no han terminado y se retira su solicitud pendiente',
                '10. Derechos del interesado >  > también sale de las campañas que no han terminado y se retira su solicitud pendiente',
            ],
            'after' => [
                '10. Derechos del interesado >  > al darse de baja, también sale de las campañas que no han terminado y se retira su solicitud pendiente, y recuperar la cuenta no las devuelve',
            ],
        ],
        'La ficha de socio bloqueada: quién puede leerla se dice en el plazo de conservación del módulo de socios.' => [
            'before' => [
                'Socios > Datos y finalidad > solo puede consultarla la persona autorizada de la asociación y usted, si pide una copia de sus datos',
                '7. Plazo de conservación > Datos de socios > deja de aparecer y de usarse, y solo puede consultarla la persona autorizada, para ponerla a disposición de jueces y tribunales, del ministerio fiscal o de las administraciones públicas competentes para exigir posibles responsabilidades derivadas del tratamiento',
            ],
            'after' => [
                'Socios > Datos y finalidad > deja de aparecer y de usarse, y solo puede consultarla la persona autorizada de la asociación, para ponerla a disposición de jueces y tribunales, del ministerio fiscal o de las administraciones públicas competentes para exigir posibles responsabilidades derivadas del tratamiento, y usted, si pide una copia de sus datos',
                '7. Plazo de conservación > Datos de socios > deja de aparecer y de usarse, y solo puede consultarla la persona autorizada',
            ],
        ],
        'El final de la huella de inscripción repetida se une según los módulos que haya.' => [
            'before' => [
                'Prevención de inscripciones repetidas > Conservación > se borra cuando empieza el torneo o termina la mesa',
            ],
            'after' => [
                'Prevención de inscripciones repetidas > Datos y finalidad > cuando se inscribe desde la web guardamos una huella de su dirección ip y de su navegador que no permite recuperarlos, para detectar inscripciones repetidas',
                'Prevención de inscripciones repetidas > Conservación > se borra cuando termina la mesa o empieza el torneo',
            ],
        ],
        'Los anuncios en otras plataformas enumeran lo que anuncian y dicen una sola vez cómo es el extracto.' => [
            'before' => [
                'Anuncios en otras plataformas > Datos y finalidad > en las encuestas y los temas del foro el extracto es de lo que se ha escrito, sin el nombre de quien lo escribe',
                'Anuncios en otras plataformas > Conservación > lo enviado a una plataforma no se puede retirar desde la web:',
            ],
            'after' => [
                'Anuncios en otras plataformas > Datos y finalidad > el extracto de lo que escribe una persona no lleva el nombre de quien lo escribe',
                'Anuncios en otras plataformas > Conservación > lo enviado a una plataforma no se puede retirar desde la web, hay que borrarlo en esa plataforma',
            ],
        ],
        'Las ventanas emergentes son un uso propio del módulo de anuncios, aparte de las propuestas.' => [
            'before' => [
                'Portal de transparencia > Base legal > obligación legal de atender el derecho de los socios a la información (art. 6.1.c rgpd) para las solicitudes, ejecución de la relación asociativa (art. 6.1.b) para las propuestas e interés legítimo en informar de quién forma la junta (art. 6.1.f) para los cargos',
                'Propuestas y ventanas emergentes > Base legal > ejecución del servicio que usted solicita (art. 6.1.b rgpd) para las propuestas e interés legítimo en no molestarle con lo ya visto (art. 6.1.f) para las ventanas',
                'Propuestas y ventanas emergentes > Conservación > las ventanas vistas, mientras exista la cuenta',
            ],
            'after' => [
                'Portal de transparencia > Base legal > obligación legal de atender el derecho de los socios a la información (art. 6.1.c rgpd) para las solicitudes, ejecución de la relación asociativa (art. 6.1.b) para las propuestas e interés legítimo en informar de quién forma la junta y en saber quién respondió cada cosa (art. 6.1.f) para los cargos y las respuestas',
                'Ventanas emergentes > Datos y finalidad > qué ventanas emergentes ha visto o cerrado, y cuándo, para no volver a mostrárselas en otro dispositivo',
            ],
        ],
        'La moderación del foro es un uso del foro, y la convivencia del core habla solo de mensajes privados.' => [
            'before' => [
                'Convivencia y moderación > Datos y finalidad > las denuncias de mensajes privados o del foro, con su motivo y una nota (en los mensajes privados, también una copia del mensaje y de los cercanos), las retiradas temporales de la mensajería o del foro y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones',
                'Convivencia y moderación > Conservación > el registro de la moderación del foro, {{plazo_registros}}',
                'Convivencia y moderación > Conservación > las denuncias del foro cuentan desde que se resuelven y las suspensiones desde que terminan',
                '7. Plazo de conservación >  > historial de roles, accesos de la administración como otra cuenta y registro de la moderación del foro:',
                '7. Plazo de conservación >  > las denuncias del foro, desde que se resuelven, y las suspensiones, desde que terminan',
            ],
            'after' => [
                'Convivencia y moderación > Datos y finalidad > las denuncias de mensajes privados, con su motivo y una nota (y también una copia del mensaje y de los cercanos), las retiradas temporales de la mensajería y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones',
                'Moderación del foro > Datos y finalidad > las denuncias del foro, con su motivo y una nota, las suspensiones temporales y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones',
                'Moderación del foro > Conservación > el registro de la moderación del foro, {{plazo_registros}}',
                'Moderación del foro > Conservación > las denuncias cuentan desde que se resuelven y las suspensiones desde que terminan',
            ],
        ],
        '"Quién gestiona cada cosa" enumera las cosas según los módulos que haya.' => [
            'before' => [
                'Quién gestiona cada cosa > Datos y finalidad > quién creó o cambió cada cosa que se gestiona en la web, como el inventario, los contactos, los eventos, los torneos o las encuestas, para saber quién hizo cada cambio',
            ],
            'after' => [
                'Quién gestiona cada cosa > Datos y finalidad > quién creó o cambió cada cosa que se gestiona en la web, como los eventos, los torneos, los contactos, las encuestas o el inventario, para saber quién hizo cada cambio',
            ],
        ],
        'La contabilidad es un uso propio del módulo de tesorería.' => [
            'before' => [
                'Quién gestiona cada cosa > Base legal > la contabilidad se lleva por obligación legal (art. 6.1.c)',
                'Quién gestiona cada cosa > Conservación > la contabilidad es distinta:',
                'Quién gestiona cada cosa > Conservación > sus anotaciones se conservan lo que obliga la ley, aunque se anonimice la cuenta, y siguen llevando el nombre de quien paga o cobra',
                'Cookies y medición de uso > Base legal > cumplimiento de obligaciones legales, como poder demostrar su consentimiento (art. 6.1.c y art. 7.1 rgpd)',
            ],
            'after' => [
                'Elección sobre las cookies > Base legal > cumplimiento de obligaciones legales, como poder demostrar su consentimiento (art. 6.1.c y art. 7.1 rgpd)',
            ],
        ],
        'El foro y los mensajes privados se separan, para que ningún título nombre algo que el sitio no tiene.' => [
            'before' => [
                'Convivencia y moderación > Base legal > interés legítimo en la convivencia del sitio (art. 6.1.f rgpd), también para las denuncias de mensajes privados',
                'Foro y mensajes privados > Datos y finalidad > lo que usted escribe y publica, para que pueda participar y hablar con otras personas del sitio',
                'Foro y mensajes privados > Conservación > los mensajes que usted borra en el foro se vacían a los 30 días, y en los mensajes privados pierden el texto al momento',
                'Foro y mensajes privados > Conservación > al anonimizarla, lo que publicó en el foro se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas, y sus mensajes privados pierden el texto',
            ],
            'after' => [
                'Foro > Datos y finalidad > lo que usted escribe y publica en el foro, sus personajes, sus "me gusta", lo que sigue y hasta dónde ha leído, y lo que se decide al moderar, para que pueda participar y hablar con otras personas del sitio',
                'Foro > Conservación > los mensajes que usted borra en el foro se vacían a los 30 días',
                'Foro > Conservación > al anonimizarla, lo que publicó se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas',
                'Mensajes privados > Datos y finalidad > lo que usted escribe en una conversación, para que pueda hablar con otras personas del sitio',
                'Mensajes privados > Conservación > los mensajes privados que usted borra pierden el texto al momento',
                'Mensajes privados > Conservación > al anonimizarla, sus mensajes privados pierden el texto',
            ],
        ],
        'Los avisos que no se pueden desactivar se enumeran según los módulos que haya.' => [
            'before' => [
                'Avisos y notificaciones > Obligatorio > los avisos sobre su cuenta y sobre lo que usted ha solicitado o le afecta directamente (inscripciones, reservas, cuotas, suspensiones del foro o la fecha elegida en una encuesta), sí',
            ],
            'after' => [
                'Avisos y notificaciones > Obligatorio > los avisos sobre su cuenta y sobre lo que usted ha solicitado o le afecta directamente (cuotas, inscripciones, reservas, la fecha elegida en una encuesta y suspensiones del foro), sí',
            ],
        ],
        'La plantilla dice "si la asociación lo ha activado" de lo que es opcional en las estadísticas de uso, y el texto montado dice lo que el sitio hace. El bloque de medición de uso del apartado 5 se separa del de cookies y remite al apartado 13.' => [
            'before' => [
                'Cookies y medición de uso > Datos y finalidad > lo que se mide y cómo está en el apartado 13',
                '13. Estadísticas de uso >  > si la asociación mide el uso del sitio, usamos una herramienta de estadísticas para saber qué partes de la web se usan',
                '13. Estadísticas de uso > Reproducciones de la visita > si la asociación lo ha activado, en algunas páginas públicas se guarda también una reproducción de la visita, con dónde se pulsa y hasta dónde se baja, con los textos y los formularios ocultos según lo que configure la asociación',
                '13. Estadísticas de uso > Errores del navegador > si la asociación lo ha activado, contamos los errores de la página, sin su mensaje, y en qué página ocurren',
                '13. Estadísticas de uso > Panel de gestión > si la asociación lo ha activado, medimos también el panel de gestión, aparte de la web pública, para saber qué usa el equipo',
            ],
            'after' => [
                'Medición de uso > Datos y finalidad > medimos las visitas y algunas acciones sin su nombre, su correo ni nada de lo que escribe, salvo lo que busca en el buscador del sitio',
                'Medición de uso > Datos y finalidad > lo que se mide y cómo está en el apartado 13',
                '13. Estadísticas de uso >  > para saber qué partes de la web se usan, medimos las visitas y el uso del sitio con una herramienta de estadísticas',
                '13. Estadísticas de uso > Reproducciones de la visita > en algunas páginas públicas se guarda también una reproducción de la visita, con dónde se pulsa y hasta dónde se baja, con los textos y los formularios ocultos según lo que configure la asociación',
                '13. Estadísticas de uso > Errores del navegador > contamos los errores de la página, sin su mensaje, y en qué página ocurren',
                '13. Estadísticas de uso > Panel de gestión > medimos también el panel de gestión, aparte de la web pública, para saber qué usa el equipo',
            ],
        ],
        'La elección sobre las cookies es un uso propio del módulo de cookies, y la medición de uso es un bloque del core con otro título.' => [
            'before' => [
                'Cookies y medición de uso > Datos y finalidad > su elección sobre las cookies, que guardamos junto con un identificador de visitante, su cuenta si tiene la sesión iniciada, los datos de su navegador y una huella de su dirección ip que no permite recuperarla, para poder demostrar que la dio',
                'Cookies y medición de uso > Obligatorio > puede rechazar las cookies que no sean necesarias, y si su navegador pide no ser rastreado (do not track o global privacy control), no medimos nada',
                'Cookies y medición de uso > Conservación > véase nuestra política de cookies',
                '6. Categorías de datos personales > Datos de navegación > dirección ip, tipo de navegador, huellas de la ip y del navegador que no permiten recuperarlos, sesiones, páginas visitadas y búsquedas, su elección sobre las cookies y sus preferencias de avisos (véase nuestra política de cookies)',
            ],
            'after' => [
                'Elección sobre las cookies > Datos y finalidad > su elección sobre las cookies, que guardamos junto con un identificador de visitante, su cuenta si tiene la sesión iniciada, los datos de su navegador y una huella de su dirección ip que no permite recuperarla, para poder demostrar que la dio',
                'Elección sobre las cookies > Obligatorio > puede rechazar las cookies que no sean necesarias',
                'Elección sobre las cookies > Conservación > mientras su elección valga y, después, durante {{plazo_cookies}}',
                'Elección sobre las cookies > Conservación > véase nuestra política de cookies',
                'Medición de uso > Obligatorio > si su navegador pide no ser rastreado (do not track o global privacy control), no medimos nada',
                '6. Categorías de datos personales > Datos de navegación > dirección ip, tipo de navegador, huellas de la ip y del navegador que no permiten recuperarlos, sesiones, páginas visitadas, búsquedas, su elección sobre las cookies y sus preferencias de avisos (véase nuestra política de cookies)',
            ],
        ],
        'Las categorías recogen lo que pone cada módulo: el número de socio, el teléfono y la dirección van a las categorías de socios, y los contactos de otras organizaciones a las suyas.' => [
            'before' => [
                '6. Categorías de datos personales > Datos identificativos > nombre, apellidos, nombre público y número de socio',
                '6. Categorías de datos personales > Datos de contacto > correo electrónico, teléfono y dirección postal, también los de las personas de contacto de otras organizaciones',
            ],
            'after' => [
                '6. Categorías de datos personales > Datos identificativos > nombre, apellidos y nombre público',
                '6. Categorías de datos personales > Datos de contacto > correo electrónico y teléfono',
                '6. Categorías de datos personales > Datos de socios > número de socio, teléfono, dirección postal, fecha de nacimiento, tipo de socio, fechas de alta y baja, y cuotas',
                '6. Categorías de datos personales > Datos de contacto de otras organizaciones > cargo, correo electrónico, teléfono y notas de las personas de contacto de otras organizaciones',
            ],
        ],
        'Destinatarios y transferencias son líneas de cada módulo.' => [
            'before' => [
                '8. Destinatarios de los datos >  > alojamiento y servidores, envío de correo, almacenamiento de imágenes, medición de uso (si la asociación la tiene activada) y, si está suscrito, envío del boletín',
                '8. Destinatarios de los datos >  > si participa en un torneo, cualquiera puede ver su nombre en la lista de inscritos (si el torneo la muestra), en las rondas con sus resultados y en la clasificación',
                '8. Destinatarios de los datos >  > si dirige una mesa, cualquiera puede ver su nombre, salvo que elija no mostrarlo',
                '9. Transferencias internacionales >  > lo mismo ocurre con los servicios de contenido incrustado en el foro y, si la asociación los usa, con las plataformas de anuncios, que pueden tratar lo que se anuncia, incluido el nombre público del autor de un artículo',
            ],
            'after' => [
                '8. Destinatarios de los datos >  > cualquier persona, que puede ver su nombre si dirige una mesa, salvo que elija no mostrarlo',
                '8. Destinatarios de los datos >  > cualquier persona, que puede ver su nombre si participa en un torneo, en la lista de inscritos (si el torneo la muestra), en las rondas con sus resultados y en la clasificación',
                '9. Transferencias internacionales >  > las plataformas de anuncios, si la asociación las usa, también pueden tratar lo que se anuncia, incluido el nombre público del autor de un artículo, fuera del espacio económico europeo',
                '9. Transferencias internacionales >  > no las contrata la asociación y se rigen por sus propias políticas de privacidad',
                '9. Transferencias internacionales >  > los servicios de contenido incrustado en el foro también pueden tratar datos fuera del espacio económico europeo',
            ],
        ],
        'La baja de la cuenta pone lo que dice cada módulo en frases propias.' => [
            'before' => [
                'Inscripciones y reservas > Datos y finalidad > al anonimizar la cuenta se cancelan sus reservas futuras que no estén ligadas a una actividad',
                '10. Derechos del interesado >  > al darse de baja se borra la copia de datos que tuviera y se cancelan sus plazas en eventos, mesas y torneos que no han empezado',
            ],
            'after' => [
                '10. Derechos del interesado >  > al darse de baja se borra la copia de datos que tuviera',
                '10. Derechos del interesado >  > se cancelan sus plazas en eventos, mesas y torneos que no han empezado, y recuperar la cuenta no las devuelve',
                '10. Derechos del interesado >  > darse de baja de la cuenta no es la baja como socio:',
                '10. Derechos del interesado >  > al anonimizar la cuenta se cancelan sus reservas futuras que no estén ligadas a una actividad',
            ],
        ],
        'Los logros dicen que se guarda el historial de lo que se concede o se retira, con el motivo que escribe el equipo.' => [
            'before' => [
            ],
            'after' => [
                'Logros > Datos y finalidad > guardamos también el historial de lo que se concede o se retira, con el motivo que escribe el equipo',
                'Logros > Conservación > al anonimizarla se borran, y del historial queda solo qué se concedió o se retiró, sin su nombre ni el motivo',
            ],
        ],
        'La medición de uso no nombra una función que el sitio puede no tener: en vez de "crear un hilo" dice "publicar algo".' => [
            'before' => [
                'Cookies y medición de uso > Datos y finalidad > si la asociación mide el uso del sitio, medimos las visitas y algunas acciones sin su nombre, su correo ni nada de lo que escribe, salvo lo que busca en el buscador del sitio',
            ],
            'after' => [
            ],
        ],
        'Una frase pasa de un bloque o de una línea a otra porque el bloque se reparte o cambia de título (Propuestas y ventanas emergentes, Foro y mensajes privados, Cookies y medición de uso, Datos de socios), o la frase cambia de módulo. La frase en sí no cambia.' => [
            'before' => [
                'Anuncios en otras plataformas > Conservación > hay que borrarlo en esa plataforma',
                'Logros > Conservación > al anonimizarla se borran',
                'Propuestas y ventanas emergentes > Datos y finalidad > si propone un evento o un artículo, su propuesta, las notas de la revisión y lo que escriba al pedirla',
                'Propuestas y ventanas emergentes > Obligatorio > no',
                'Propuestas y ventanas emergentes > Conservación > las propuestas rechazadas se conservan {{plazo_propuestas}} y después se borran',
                'Propuestas y ventanas emergentes > Conservación > lo que se publica sigue en la web',
                'Convivencia y moderación > Conservación > no se borran una denuncia abierta, una suspensión en vigor ni la última entrada que explica por qué algo sigue oculto',
                'Convivencia y moderación > Conservación > al anonimizar la cuenta se quitan los motivos de lo que se decidió sobre ella y queda qué se hizo y cuándo, sin su nombre',
                'Foro y mensajes privados > Datos y finalidad > los mensajes privados solo los ven quienes participan en la conversación',
                'Foro y mensajes privados > Datos y finalidad > si alguien denuncia un mensaje, la moderación ve una copia de ese mensaje y de los cercanos',
                'Foro y mensajes privados > Base legal > ejecución del servicio que usted solicita (art. 6.1.b rgpd)',
                'Foro y mensajes privados > Obligatorio > no',
                'Foro y mensajes privados > Obligatorio > si no participa, no tratamos estos datos',
                'Foro y mensajes privados > Conservación > mientras la cuenta esté activa',
                'Cookies y medición de uso > Base legal > la medición de uso se basa en el interés legítimo de mejorar el sitio (art. 6.1.f)',
                'Cookies y medición de uso > Obligatorio > no',
                'Cookies y medición de uso > Conservación > la indicada en el apartado 7',
                '6. Categorías de datos personales > Datos de socios > fecha de nacimiento, tipo de socio, fechas de alta y baja, y cuotas',
                '6. Categorías de datos personales > Lo que usted escribe > mensajes, publicaciones y respuestas a encuestas',
                '7. Plazo de conservación > Datos de socios > si vuelve a hacerse socio, se recupera, siempre que no se haya anonimizado',
                '7. Plazo de conservación > Datos de socios > si usted lo pide, la asociación puede vaciarla antes de tiempo',
                '7. Plazo de conservación > Datos fiscales y contables > mientras hagan falta para justificar las cuentas, una subvención o una deuda',
                '7. Plazo de conservación > Logros, solicitudes y propuestas al portal de transparencia y ventanas emergentes vistas > mientras exista la cuenta',
                '7. Plazo de conservación > Logros, solicitudes y propuestas al portal de transparencia y ventanas emergentes vistas > las propuestas de eventos y artículos rechazadas se conservan {{plazo_propuestas}} y después se borran',
                '7. Plazo de conservación >  > {{plazo_registros}}',
                '7. Plazo de conservación >  > de un rol que la persona sigue teniendo se conserva la entrada que lo explica',
                '7. Plazo de conservación >  > los accesos cuentan desde que terminan',
                '7. Plazo de conservación > Inscripciones, reservas y respuestas a encuestas de quien tiene cuenta > mientras la cuenta exista',
                '7. Plazo de conservación > Inscripciones, reservas y respuestas a encuestas de quien tiene cuenta > al anonimizarla, quedan sin datos que identifiquen a la persona',
                '7. Plazo de conservación > Conversaciones de mensajes privados ligadas a una actividad > se borran 180 días después de cerrarse',
                '9. Transferencias internacionales >  > algunos proveedores que usamos pueden tratar datos fuera del espacio económico europeo (alojamiento de imágenes, envío de correo y envío del boletín)',
                '10. Derechos del interesado >  > no es la baja como socio:',
                '10. Derechos del interesado >  > recuperar la cuenta no las devuelve',
            ],
            'after' => [
                'Socios > Datos y finalidad > si vuelve a hacerse socio, se recupera, siempre que no se haya anonimizado',
                'Socios > Datos y finalidad > si usted lo pide, la asociación puede vaciarla antes de tiempo',
                'Correo de avisos de quien organiza > Obligatorio > no',
                'Mesas de juego y campañas > Datos y finalidad > el nombre, los apellidos, el correo, el teléfono y las notas de quien dirige una mesa o una campaña sin tener cuenta, para mostrar quién dirige y avisarle de lo que pasa en su mesa',
                'Historial de inscripciones en mesas > Base legal > interés legítimo en el control de los cambios (art. 6.1.f rgpd)',
                'Historial de inscripciones en mesas > Obligatorio > no',
                'Historial de inscripciones en mesas > Conservación > se borra 12 meses después de la mesa',
                'Resultados de torneos > Base legal > ejecución del servicio que usted solicita (art. 6.1.b rgpd)',
                'Resultados de torneos > Conservación > la indicada en el apartado 7',
                'Correo de avisos de quien organiza un torneo > Obligatorio > no',
                'Contactos de otras organizaciones > Datos y finalidad > el nombre, el cargo, el correo, el teléfono y las notas de quien atiende a la asociación en otras organizaciones, como tiendas, proveedores o instituciones, y lo hablado con su organización',
                'Logros > Datos y finalidad > las actividades en las que participa (con su papel y la fecha), los logros, los puntos y los retos que consigue, y los reconocimientos que da o recibe de otras personas, para calcular sus logros',
                'Portal de transparencia > Datos y finalidad > las solicitudes de documentación o información a la junta y su respuesta, las propuestas para el orden del día y su respuesta, y el nombre, el cargo y las fechas de quienes forman la junta',
                'Propuestas > Datos y finalidad > si propone un evento o un artículo, su propuesta, las notas de la revisión y lo que escriba al pedirla',
                'Propuestas > Base legal > ejecución del servicio que usted solicita (art. 6.1.b rgpd)',
                'Propuestas > Obligatorio > no',
                'Propuestas > Conservación > las propuestas rechazadas se conservan {{plazo_propuestas}} y después se borran',
                'Propuestas > Conservación > lo que se publica sigue en la web',
                'Ventanas emergentes > Base legal > interés legítimo en no molestarle con lo ya visto (art. 6.1.f rgpd)',
                'Ventanas emergentes > Obligatorio > no',
                'Ventanas emergentes > Conservación > mientras exista la cuenta',
                'Convivencia y moderación > Base legal > interés legítimo en la convivencia del sitio (art. 6.1.f rgpd)',
                'Contabilidad > Conservación > la indicada en el apartado 7',
                'Quién lleva las cuentas > Obligatorio > se anota solo al usarlas',
                'Quién lleva las cuentas > Conservación > al anonimizar la cuenta de usuario, deja de llevar su nombre',
                'Foro > Base legal > ejecución del servicio que usted solicita (art. 6.1.b rgpd)',
                'Foro > Obligatorio > no',
                'Foro > Obligatorio > si no participa, no tratamos estos datos',
                'Foro > Conservación > mientras la cuenta esté activa',
                'Moderación del foro > Base legal > interés legítimo en la convivencia del sitio (art. 6.1.f rgpd)',
                'Moderación del foro > Obligatorio > no',
                'Moderación del foro > Obligatorio > solo si denuncia o si hay que moderar lo que hace',
                'Moderación del foro > Conservación > no se borran una denuncia abierta, una suspensión en vigor ni la última entrada que explica por qué algo sigue oculto',
                'Moderación del foro > Conservación > al anonimizar la cuenta se quitan los motivos de lo que se decidió sobre ella y queda qué se hizo y cuándo, sin su nombre',
                'Mensajes privados > Datos y finalidad > los mensajes privados solo los ven quienes participan en la conversación',
                'Mensajes privados > Datos y finalidad > si alguien denuncia un mensaje, la moderación ve una copia de ese mensaje y de los cercanos',
                'Mensajes privados > Base legal > ejecución del servicio que usted solicita (art. 6.1.b rgpd)',
                'Mensajes privados > Obligatorio > no',
                'Mensajes privados > Obligatorio > si no participa, no tratamos estos datos',
                'Mensajes privados > Conservación > mientras la cuenta esté activa',
                'Elección sobre las cookies > Obligatorio > no',
                'Medición de uso > Base legal > la medición de uso se basa en el interés legítimo de mejorar el sitio (art. 6.1.f)',
                'Medición de uso > Obligatorio > no',
                'Medición de uso > Conservación > la indicada en el apartado 7',
                '6. Categorías de datos personales > Lo que usted escribe > mensajes, respuestas a encuestas y publicaciones',
                '7. Plazo de conservación > Conversaciones de mensajes privados ligadas a una mesa o a una campaña > se borran 180 días después de cerrarse',
                '7. Plazo de conservación > Registro de logros > mientras exista la cuenta',
                '7. Plazo de conservación > Registro de solicitudes y propuestas al portal de transparencia > mientras exista la cuenta',
                '7. Plazo de conservación > Registro de ventanas emergentes vistas > mientras exista la cuenta',
                '7. Plazo de conservación > Cuentas y justificantes > mientras hagan falta para justificar las cuentas, una subvención o una deuda',
                '7. Plazo de conservación > Cuentas y justificantes > no se borran solos',
                '7. Plazo de conservación > Cuentas y justificantes > si usted pide que se borren sus datos, la asociación lo revisa y puede retirar su nombre, también de unas cuentas ya aprobadas, sin cambiar las cifras',
                '7. Plazo de conservación > Movimientos del banco > su texto se borra al aprobarse las cuentas de su ejercicio',
                '7. Plazo de conservación > Movimientos del banco > el de un movimiento sin resolver, al aprobarse las del siguiente',
                '7. Plazo de conservación > Historial de cambios de las cuentas > {{plazo_registros}}',
                '7. Plazo de conservación > Historial de cambios de las cuentas > nunca se borra lo posterior a las últimas cuentas aprobadas',
                '7. Plazo de conservación > Registro de la moderación del foro > {{plazo_registros}}',
                '7. Plazo de conservación > Registro de la moderación del foro > las denuncias, desde que se resuelven, y las suspensiones, desde que terminan',
                '7. Plazo de conservación > Datos de inscripciones, reservas y respuestas a encuestas de quien tiene cuenta > mientras la cuenta exista',
                '7. Plazo de conservación > Datos de inscripciones, reservas y respuestas a encuestas de quien tiene cuenta > al anonimizarla, quedan sin datos que identifiquen a la persona',
                '7. Plazo de conservación >  > las propuestas de eventos y artículos rechazadas se conservan {{plazo_propuestas}} y después se borran',
                '7. Plazo de conservación > Historial de roles y accesos de la administración como otra cuenta > {{plazo_registros}}',
                '7. Plazo de conservación > Historial de roles y accesos de la administración como otra cuenta > de un rol que la persona sigue teniendo se conserva la entrada que lo explica',
                '7. Plazo de conservación > Historial de roles y accesos de la administración como otra cuenta > los accesos cuentan desde que terminan',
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
        $analytics = Mockery::mock(AnalyticsConfigurationInterface::class);
        $analytics->shouldReceive('enabled')->andReturn(true);
        $analytics->shouldReceive('installation')->andReturn(new AnalyticsInstallationDTO('https://stats.example.test/script.js', '0190a8d2-7c1e-7cc4-9f3e-0123456789ab', null, 'https://stats.example.test'));
        $analytics->shouldReceive('heatmapPaths')->andReturn(AnalyticsPathPattern::listFrom('/eventos'));
        $analytics->shouldReceive('capturesErrors')->andReturn(true);
        $analytics->shouldReceive('measuresPanel')->andReturn(true);
        $this->app->instance(AnalyticsConfigurationInterface::class, $analytics);
        $settings = Mockery::mock(AnalyticsSettingsServiceInterface::class);
        $settings->shouldReceive('current')->andReturn(new AnalyticsSettingsDTO);
        $this->app->instance(AnalyticsSettingsServiceInterface::class, $settings);

        $assembled = $this->units($this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble()->html);
        $reviewed = $this->units(PrivacyPolicyTemplate::content());

        $before = [];
        $after = [];

        foreach (self::CHANGES as $change) {
            array_push($before, ...$change['before']);
            array_push($after, ...$change['after']);
        }

        $this->assertEqualsCanonicalizing(array_values(array_unique($before)), array_values(array_diff($reviewed, $assembled)), 'Reviewed sentences that are gone: left, listed but not gone, right, gone and not listed');
        $this->assertEqualsCanonicalizing(array_values(array_unique($after)), array_values(array_diff($assembled, $reviewed)), 'New sentences: left, listed but not new, right, new and not listed');
    }

    /**
     * Each sentence with its place: the block of section 5 and the label of the field, or the section and the label
     * of the item («Boletín > Base legal > su consentimiento (art. 6.1.a rgpd)»).
     *
     * @return list<string>
     */
    private function units(string $html): array
    {
        preg_match_all('#<(h2|h3|li|p)>(.*?)</\1>#s', $html, $elements, PREG_SET_ORDER);
        $section = '';
        $block = '';
        $units = [];

        foreach ($elements as [, $tag, $body]) {
            if ($tag === 'h2') {
                $section = trim(strip_tags($body));
                $block = '';

                continue;
            }

            if ($tag === 'h3') {
                $block = trim(strip_tags($body));

                continue;
            }

            $label = '';
            $rest = $body;

            if ($tag === 'li' && preg_match('#^\s*<strong>([^<]+?):?</strong>:?\s*(.*)#s', $body, $found) === 1) {
                $label = trim(rtrim(trim($found[1]), ':'));
                $rest = $found[2];
            }

            $plain = trim(html_entity_decode(strip_tags($rest)));

            if (str_starts_with($section, '5.') && $block !== '') {
                $context = $block.' > '.$label;
            } else {
                if ($label === '' && $tag === 'li' && str_contains($plain, ':')) {
                    [$prefix, $after] = explode(':', $plain, 2);

                    if (mb_strlen($prefix) <= 100) {
                        $label = $prefix;
                        $plain = trim($after);
                    }
                }

                $context = $section.' > '.$label;
            }

            foreach (preg_split('/(?<!\bart\.)(?<=[.;:])\s+/u', $plain) ?: [] as $sentence) {
                $sentence = rtrim(mb_strtolower(trim($sentence)), '. ');

                if ($sentence !== '') {
                    $units[] = $context.' > '.$sentence;
                }
            }
        }

        return array_values(array_unique($units));
    }
}
