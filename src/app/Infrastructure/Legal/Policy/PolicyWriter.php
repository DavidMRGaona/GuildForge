<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Text\PolicyEnumeration;

/**
 * Writes the privacy policy from the pieces of the modules in it (core#1285). What belongs to the core is
 * written here, with its gaps filled by what the modules say in their slots: a sentence with nothing to put in
 * its gap is left out whole, and a block several modules share appears when one of them has something to say.
 * No sentence names a module, so what the policy says follows what the site has. The retention labels
 * ({{plazo_*}}) and the data of the association ({{nombre}}…) stay as gaps for when the page is shown.
 *
 * Modules come in the order of the core (PolicyModuleOrder) and each module's pieces in their own order, so the
 * text is the same for the same set of modules. Pure: it reads nothing, the assembler decides which modules and where their text comes from.
 *
 * @internal
 */
final readonly class PolicyWriter
{
    /** The section of retention periods, which the pieces of the modules refer to with {{apartado_plazos}} */
    private const string RETENTION_SECTION = '7';

    private PolicyPhrases $slots;

    /** @var list<PolicyPiecesDTO> in the order of the core */
    private array $modules;

    /**
     * @param  list<PolicyPiecesDTO>  $modules  in any order: the core puts them in its own (PolicyModuleOrder)
     */
    public function __construct(array $modules, private UsageMeasurementDTO $usage = new UsageMeasurementDTO)
    {
        $this->modules = PolicyModuleOrder::sort($modules);
        $this->slots = new PolicyPhrases($this->modules);
    }

    public function write(): string
    {
        $html = implode("\n\n", array_filter([
            PolicyFixedText::opening(),
            $this->uses(),
            $this->categories(),
            $this->retention(),
            $this->recipients(),
            $this->transfers(),
            $this->rights(),
            PolicyFixedText::minorsAndSecurity(),
            $this->statistics(),
            PolicyFixedText::changes($this->usage->measured ? 14 : 13),
        ], static fn (string $part): bool => $part !== ''))."\n";

        $html = str_replace('{{apartado_plazos}}', self::RETENTION_SECTION, $html);

        return str_replace('{{anunciado}}', $this->slots->join(PolicyListSlot::Announced, true, ['publica un artículo, un evento o una galería']), $html);
    }

    private function uses(): string
    {
        $blocks = [];
        $placed = [];

        foreach (PolicyModuleOrder::SECTION_FIVE as $step) {
            if (is_string($step)) {
                $blocks[] = $this->{$step}();

                continue;
            }

            foreach ($step as $module) {
                $placed[$module] = true;
                array_push($blocks, ...$this->usesOf($module));
            }
        }

        // The modules the core does not know come last, in order
        foreach ($this->modules as $pieces) {
            if (! isset($placed[$pieces->module])) {
                array_push($blocks, ...$this->usesOf($pieces->module));
            }
        }

        return "<h2>5. Para qué usamos sus datos</h2>\n"
            .'<p>Para cada uso indicamos qué datos tratamos y para qué, la base legal, si está obligado a darlos y qué ocurre si no lo hace, y cuánto tiempo los guardamos. Los plazos se detallan en el apartado '.self::RETENTION_SECTION.".</p>\n\n"
            .implode("\n", array_filter($blocks, static fn (string $block): bool => $block !== ''));
    }

    /**
     * @return list<string>
     */
    private function usesOf(string $module): array
    {
        foreach ($this->modules as $pieces) {
            if ($pieces->module === $module) {
                return array_map($this->moduleUse(...), $pieces->uses);
            }
        }

        return [];
    }

    private function block(string $title, string $data, string $legalBasis, string $mandatory, string $retention): string
    {
        return "<h3>{$title}</h3>\n<ul>\n"
            ."<li><strong>Datos y finalidad:</strong> {$data}</li>\n"
            ."<li><strong>Base legal:</strong> {$legalBasis}</li>\n"
            ."<li><strong>Obligatorio:</strong> {$mandatory}</li>\n"
            ."<li><strong>Conservación:</strong> {$retention}</li>\n"
            ."</ul>\n";
    }

    private function moduleUse(PolicyUseDTO $use): string
    {
        return $this->block($use->title, $use->data, $use->legalBasis, $use->mandatory, $use->retention);
    }

    private function account(): string
    {
        return $this->block(
            'Su cuenta en la web',
            'Su nombre, su nombre público, su correo electrónico y su contraseña (que guardamos de forma que nadie puede leerla), para que pueda crear la cuenta, entrar en {{dominio}} y usar sus servicios. Al crear la cuenta se crea también su perfil, con su nombre público, que ven las demás personas con cuenta. Puede cambiar quién lo ve (cualquier persona, las personas con cuenta, solo los socios) u ocultarlo del todo, desde su perfil. Si lo activa, la configuración del doble factor. Si quiere, también su foto, una imagen de cabecera y su biografía. Guardamos además la fecha de su última actividad en la cuenta, para poder avisarle y dar de baja las cuentas que nadie usa. Si al crear la cuenta le pedimos que acepte los términos y condiciones, guardamos también la fecha y la versión que aceptó, para poder demostrarlo. Se borran al anonimizar la cuenta.',
            'Ejecución del servicio que usted solicita (art. 6.1.b RGPD), también para su perfil. La foto, la imagen de cabecera y la biografía son opcionales y las publica usted con su consentimiento (art. 6.1.a). Si muestra que es socio, también es voluntario. Guardamos además las direcciones anteriores de su perfil, para que nadie más las use, y tras anonimizar la cuenta queda una huella de ellas, sin fecha de fin. También el correo nuevo que esté pendiente de confirmar y, si pide restablecer la contraseña, su correo hasta la limpieza diaria. La fecha de su última actividad se guarda por el interés legítimo de la asociación en no conservar datos de cuentas que nadie usa (art. 6.1.f).',
            'El nombre, el nombre público, el correo y la contraseña, sí. Sin ellos no podemos crear la cuenta.',
            'Mientras la cuenta esté activa, con los plazos del apartado '.self::RETENTION_SECTION.'.',
        );
    }

    /**
     * The block of registrations and bookings: the places people sign up to and what can be booked are the
     * modules' phrases, the rest is the same for all of them.
     */
    private function registrations(): string
    {
        $places = $this->slots->of(PolicyListSlot::Places);
        $bookings = $this->slots->of(PolicyListSlot::Bookings);

        if ($places === [] && $bookings === []) {
            return '';
        }

        $title = match (true) {
            $places !== [] && $bookings !== [] => 'Inscripciones y reservas',
            $places !== [] => 'Inscripciones',
            default => 'Reservas',
        };

        $managed = array_values(array_filter([
            $places === [] ? null : 'su plaza en '.$this->slots->join(PolicyListSlot::Places),
            $bookings === [] ? null : $this->slots->join(PolicyListSlot::Bookings),
        ]));
        $notes = PolicyEnumeration::join(array_values(array_filter([
            $places === [] ? null : 'sus inscripciones',
            $bookings === [] ? null : $this->slots->join(PolicyListSlot::Bookings, true),
        ])), true);

        $data = 'Los datos que le pedimos en el formulario (por ejemplo nombre, correo y teléfono), para gestionar '.PolicyEnumeration::join($managed).', y comunicarnos con usted sobre ello, además de las anotaciones internas que la asociación pueda hacer sobre '.$notes.'.';

        if ($places !== [] && $this->slots->hasPhrase(PolicyListSlot::GuestOrigins, 'se inscriben en una actividad')) {
            $data .= ' En algunas actividades puede inscribirse sin cuenta.';
        }

        if ($places !== []) {
            $data .= ' Si da de baja su cuenta, se cancelan sus plazas en '.$this->slots->join(PolicyListSlot::Places).' que no han empezado, y recuperar la cuenta no las devuelve.';
        }

        return $this->block(
            $title,
            $data,
            'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
            'Sí, los datos que marcamos como necesarios. Sin ellos no podemos tramitar '.$notes.'.',
            'La indicada en el apartado '.self::RETENTION_SECTION.'.',
        );
    }

    private function duplicateGuard(): string
    {
        if (! $this->slots->has(PolicyListSlot::DuplicateGuardEnds)) {
            return '';
        }

        return $this->block(
            'Prevención de inscripciones repetidas',
            'Cuando se inscribe desde la web guardamos una huella de su dirección IP y de su navegador que por sí sola no permite recuperarlos, para detectar inscripciones repetidas.',
            'Interés legítimo en evitar inscripciones duplicadas (art. 6.1.f RGPD).',
            'Sí, la web la crea al inscribirse. Sin ella no podemos comprobar que la inscripción no está repetida.',
            'Se borra cuando '.$this->slots->join(PolicyListSlot::DuplicateGuardEnds, true).'.',
        );
    }

    private function proposals(): string
    {
        return $this->block(
            'Propuestas',
            'Si propone un evento o un artículo, su propuesta, las notas de la revisión y lo que escriba al pedirla.',
            'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
            'No.',
            'Las propuestas rechazadas se conservan {{plazo_propuestas}} y después se borran. Lo que se publica sigue en la web.',
        );
    }

    /**
     * What the core keeps to look after coexistence: what is about private messages and accounts. The modules that
     * moderate something of their own (the forum) say it in their own block.
     */
    private function coexistence(): string
    {
        return $this->block(
            'Convivencia y moderación',
            'Las denuncias de mensajes privados, con su motivo y una nota (y también una copia del mensaje y de los cercanos), las retiradas temporales de la mensajería y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones. Si la administración desactiva su cuenta y le comunica el motivo, también lo guardamos.',
            'Interés legítimo en la convivencia del sitio (art. 6.1.f RGPD).',
            'No. Solo si denuncia o si hay que moderar lo que hace.',
            'Las denuncias de mensajes privados y las retiradas de la mensajería se borran 180 días después de resolverse o terminar. El motivo de un mensaje ocultado se guarda mientras exista el mensaje, y el de una cuenta desactivada, mientras siga desactivada. Los dos se borran al anonimizar la cuenta.',
        );
    }

    private function requests(): string
    {
        return $this->block(
            'Peticiones sobre sus datos',
            'Cuando la administración atiende una petición suya sobre sus datos, por ejemplo entregarle una copia o borrarlos, guardamos qué se hizo, qué día y quién de la administración lo atendió, una huella de su correo que por sí sola no permite recuperarlo y, si tenía cuenta, su identificador. No guardamos el correo ni el resto de sus datos. Sirve para poder demostrar que se atendió su petición.',
            'Obligación legal de poder demostrar el cumplimiento del tratamiento (art. 6.1.c y art. 5.2 RGPD).',
            'No. Solo existe si usted hace una petición.',
            'La indicada en el apartado '.self::RETENTION_SECTION.'.',
        );
    }

    private function rolesHistory(): string
    {
        return $this->block(
            'Historial de roles y accesos de la administración',
            'Los roles de cada cuenta y su historial, y los accesos de la administración para ver la web como otra cuenta, con la IP y el navegador de quien accede. Sirve para saber quién tuvo cada rol y quién entró como otra persona, y para resolver problemas.',
            'Ejecución del servicio (art. 6.1.b RGPD) para los roles que tiene e interés legítimo en la seguridad del sitio (art. 6.1.f) para su historial y los accesos.',
            'Sí.',
            'La indicada en el apartado '.self::RETENTION_SECTION.'.',
        );
    }

    private function managed(): string
    {
        return $this->block(
            'Quién gestiona cada cosa',
            'Quién creó o cambió cada cosa que se gestiona en la web, como '.$this->slots->join(PolicyListSlot::ManagedThings, true, ['los eventos', 'las páginas legales']).', para saber quién hizo cada cambio.',
            'Interés legítimo en el control de los cambios (art. 6.1.f RGPD).',
            'Sí para quien gestiona la web.',
            'Mientras exista lo que se gestiona. Al anonimizar la cuenta, deja de llevar su nombre.',
        );
    }

    private function contactMessages(): string
    {
        return $this->block(
            'Mensajes de contacto',
            'Su nombre, su correo y su mensaje, para poder responderle.',
            'Interés legítimo en atender a quien nos escribe (art. 6.1.f RGPD).',
            'Los datos del formulario, sí. Sin ellos no podemos responderle.',
            'La web solo envía su mensaje por correo a la asociación y no lo guarda. La asociación lo conservará el tiempo necesario para atender su consulta.',
        );
    }

    private function privateMessages(): string
    {
        return $this->block(
            'Mensajes privados',
            'Lo que usted escribe en una conversación, para que pueda hablar con otras personas del sitio. Los mensajes privados solo los ven quienes participan en la conversación. Si alguien denuncia un mensaje, la moderación ve una copia de ese mensaje y de los cercanos.',
            'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
            'No. Si no participa, no tratamos estos datos.',
            'Mientras la cuenta esté activa. Los mensajes privados que usted borra pierden el texto al momento. Al anonimizarla, sus mensajes privados pierden el texto.',
        );
    }

    private function photographs(): string
    {
        return $this->block(
            'Fotografías',
            'Las fotografías de eventos y actividades en las que usted aparece, para difundir la actividad de la asociación en este sitio. Pueden publicarse también en los canales de la asociación en otras plataformas.',
            'Su consentimiento (art. 6.1.a RGPD) para las fotografías en las que usted es protagonista y, siempre, para las de menores. Las vistas generales de una actividad, en las que aparece de forma accesoria, se publican por el interés legítimo de la asociación en difundir lo que hace (art. 6.1.f RGPD). Puede retirar su consentimiento u oponerse cuando quiera, y retiraremos la fotografía.',
            'No. Si no lo autoriza, no publicamos fotografías en las que usted sea protagonista.',
            'Hasta que retire su consentimiento, se oponga o pida que se retire la fotografía.',
        );
    }

    private function notices(): string
    {
        $mandatory = $this->slots->has(PolicyListSlot::MandatoryNotices)
            ? ' ('.$this->slots->join(PolicyListSlot::MandatoryNotices).')'
            : '';

        return $this->block(
            'Avisos y notificaciones',
            'Su cuenta y sus preferencias, para avisarle de lo que le afecta (en la web, por correo y, si lo activa, en su navegador). Guardamos también un registro de los correos que le enviamos (destinatario, asunto y estado de cada uno), y, si falla, el motivo del fallo, para saber si llegan y resolver los fallos. Si lo activa, guardamos también los datos de su navegador para los avisos en él. Sus preferencias de correo, las pausas y los temas que silencie se guardan para respetar lo que usted elige.',
            'Ejecución del servicio que usted solicita (art. 6.1.b RGPD) en los avisos necesarios. Las notificaciones del navegador las activa usted con su consentimiento (art. 6.1.a). Los correos opcionales se envían por el interés legítimo de la asociación en informarle de lo que le puede interesar (art. 6.1.f), y puede desactivarlos cuando quiera. Sus preferencias se guardan para prestarle el servicio como usted lo elige (art. 6.1.b). El registro de correos se guarda por interés legítimo en que los correos lleguen (art. 6.1.f).',
            'Los avisos sobre su cuenta y sobre lo que usted ha solicitado o le afecta directamente'.$mandatory.', sí. Los demás puede elegirlos en sus ajustes.',
            'La indicada en el apartado '.self::RETENTION_SECTION.'.',
        );
    }

    private function security(): string
    {
        return $this->block(
            'Seguridad y registros',
            'Su dirección IP y el tipo de navegador, que guardamos con su sesión mientras dura, para mantenerla abierta y proteger el sitio de accesos indebidos. Los errores del servidor, que pueden llevar una dirección IP, para detectar fallos. Para frenar abusos, la web cuenta durante unos minutos u horas los intentos que hace cada dirección IP.',
            'Interés legítimo en la seguridad del sitio (art. 6.1.f RGPD).',
            'Sí. Sin ellos el sitio no puede funcionar con seguridad.',
            'La indicada en el apartado '.self::RETENTION_SECTION.'.',
        );
    }

    private function measurement(): string
    {
        if (! $this->usage->measured) {
            return '';
        }

        return $this->block(
            'Medición de uso',
            'Medimos las visitas y algunas acciones sin su nombre, su correo ni nada de lo que escribe, salvo lo que busca en el buscador del sitio. Lo que se mide y cómo está en el apartado 13.',
            'La medición de uso se basa en el interés legítimo de mejorar el sitio (art. 6.1.f).',
            'No. Si su navegador pide no ser rastreado (Do Not Track o Global Privacy Control), no medimos nada.',
            'La indicada en el apartado '.self::RETENTION_SECTION.'.',
        );
    }

    /**
     * The section of statistics: only when the site measures its use, and only the optional parts that are on.
     */
    private function statistics(): string
    {
        return $this->usage->measured
            ? UsageStatisticsSection::html(13, $this->usage->heatmaps, $this->usage->errors, $this->usage->panel)
            : '';
    }

    private function categories(): string
    {
        $items = [
            '<strong>Datos identificativos:</strong> Nombre, apellidos y nombre público.',
            '<strong>Datos de contacto:</strong> '.($this->slots->has(PolicyListSlot::Places) || $this->slots->has(PolicyListSlot::Bookings) ? 'Correo electrónico y teléfono.' : 'Correo electrónico.'),
        ];

        foreach ($this->modules as $pieces) {
            foreach ($pieces->categories as $category) {
                $items[] = '<strong>'.$category->label.':</strong> '.$category->text;
            }
        }

        $items[] = '<strong>Lo que usted escribe:</strong> '.$this->capital($this->slots->join(PolicyListSlot::Written, false, ['mensajes'])).'.';
        $items[] = '<strong>Datos de imagen:</strong> Fotografías de eventos y actividades, y su foto de perfil.';
        $fingerprints = $this->slots->has(PolicyListSlot::DuplicateGuardEnds) || $this->slots->has(PolicyListSlot::NavigationData)
            ? ['huellas de la IP y del navegador que por sí solas no permiten recuperarlos']
            : [];
        $items[] = '<strong>Datos de navegación:</strong> '.$this->capital(PolicyEnumeration::join(['dirección IP', 'tipo de navegador', ...$fingerprints, 'sesiones', 'páginas visitadas', 'búsquedas', ...$this->slots->of(PolicyListSlot::NavigationData), 'sus preferencias de avisos'])).' (véase nuestra política de cookies).';

        if ($this->slots->has(PolicyListSlot::Participation)) {
            $items[] = '<strong>Datos de participación:</strong> '.$this->capital($this->slots->join(PolicyListSlot::Participation)).'.';
        }

        $items[] = '<strong>Datos de acceso:</strong> Contraseña (guardada de forma que nadie puede leerla), la fecha de su última actividad y, si lo activa, la configuración del doble factor.';

        if ($this->slots->has(PolicyListSlot::Notes)) {
            $items[] = '<strong>Anotaciones de la asociación:</strong> Notas internas sobre '.$this->slots->join(PolicyListSlot::Notes, true).'.';
        }

        return "<h2>6. Categorías de datos personales</h2>\n<p>Las categorías de datos que tratamos son:</p>\n".$this->list($items);
    }

    private function retention(): string
    {
        $items = ['<strong>Datos de usuarios web:</strong> {{plazo_inactividad}}.'];

        if ($this->slots->has(PolicyListSlot::GuestOrigins)) {
            $items[] = '<strong>Datos de personas invitadas</strong> (quienes '.$this->slots->join(PolicyListSlot::GuestOrigins, true).' sin tener cuenta): {{plazo_invitados}}.';
        }

        // After the label the line goes on in lower case, as the lines of the core do
        array_push($items, ...array_map($this->lowerAfterLabel(...), $this->lines(static fn (PolicyPiecesDTO $pieces): array => $pieces->retention)));

        if ($this->slots->has(PolicyListSlot::OwnRecords)) {
            $items[] = 'Datos de '.$this->slots->join(PolicyListSlot::OwnRecords).' de quien tiene cuenta: mientras la cuenta exista. Al anonimizarla, quedan sin datos que identifiquen a la persona.';
        }
        $items[] = 'Las propuestas de eventos y artículos rechazadas se conservan {{plazo_propuestas}} y después se borran.';
        $items[] = 'Denuncias de mensajes privados y retiradas de la mensajería: 180 días después de resolverse o terminar. Quién creó o cambió cada cosa que se gestiona: mientras exista, sin su nombre tras anonimizar la cuenta.';
        $items[] = 'El motivo de un mensaje privado ocultado: mientras exista el mensaje. El de una cuenta desactivada: mientras siga desactivada. Los dos se borran al anonimizar la cuenta.';
        $items[] = 'Historial de roles y accesos de la administración como otra cuenta: {{plazo_registros}}. De un rol que la persona sigue teniendo se conserva la entrada que lo explica. Los accesos cuentan desde que terminan.';
        $items[] = 'Imágenes y fotografías: hasta que la persona retire su consentimiento, se oponga o pida que se retire la fotografía.';
        $items[] = 'Avisos en la web: se borran a los 90 días si están leídos y a los 180 si no lo están. La suscripción a las notificaciones del navegador se borra si no se usa durante 90 días.';
        $items[] = 'Sesiones: caducan tras un periodo de inactividad. Si elige "Recordarme", su navegador conserva un identificador hasta que cierre sesión o caduque.';
        $items[] = 'Copia de sus datos que usted pide con "Descargar mis datos": el archivo y la fecha en que la pidió se borran a los 7 días de estar lista.';
        $items[] = 'Registros técnicos: la aplicación no guarda un registro de los accesos. Los errores del servidor pueden llevar una dirección IP y se borran, como máximo, a los 14 días. Si la asociación activa el registro de los accesos que bloquea por ser de robots, ese registro también lleva la dirección IP y se borra en el mismo plazo.';
        if ($this->usage->measured) {
            $items[] = '{{estadisticas_conservacion}}';
        }

        $items[] = 'Registro de los correos que le enviamos (destinatario, asunto y estado de cada uno): durante {{plazo_correos}}. Si se anonimiza su cuenta, su dirección verificada actual se quita del registro enseguida y las anteriores desaparecen al cumplirse ese plazo.';
        $items[] = 'Registro de las peticiones sobre sus datos que ha atendido la administración: durante {{plazo_peticiones}} desde que se atienden.';
        $items[] = 'Copias de seguridad: lo que se borra puede seguir en ellas hasta que se renuevan.';

        return "<h2>7. Plazo de conservación</h2>\n<p>Los datos personales se conservarán mientras se mantenga la relación asociativa o de usuario, y una vez finalizada, durante los plazos legalmente establecidos. En concreto:</p>\n".$this->list($items);
    }

    private function recipients(): string
    {
        $providers = PolicyEnumeration::join(['alojamiento y servidores', 'envío de correo', 'almacenamiento de imágenes', ...($this->usage->measured ? ['medición de uso'] : []), ...$this->slots->of(PolicyListSlot::Processors)]);

        $items = [
            'Las administraciones públicas, cuando así lo exija la normativa vigente.',
            'Los proveedores que tratan los datos por encargo nuestro, con el contrato que exige el artículo 28 del RGPD: '.$providers.'.',
            'El servicio de notificaciones que elige su navegador, si activa las notificaciones del navegador. Solo recibe un identificador del aviso, nunca su contenido.',
            'El servicio de mapas, que recibe la dirección IP de quien abre la página "Nosotros" cuando la asociación ha indicado su ubicación, porque el mapa se carga solo, sin pulsar nada.',
            ...($this->usage->measured ? ['{{estadisticas_proveedor}}'] : []),
            ...$this->lines(static fn (PolicyPiecesDTO $pieces): array => $pieces->recipients),
            'Las demás personas del sitio, que ven lo que usted publica y su perfil, según lo que tenga elegido.',
        ];

        return "<h2>8. Destinatarios de los datos</h2>\n<p>Sus datos los reciben:</p>\n".$this->list($items);
    }

    private function transfers(): string
    {
        $outside = PolicyEnumeration::join(['alojamiento de imágenes', 'envío de correo', ...$this->slots->of(PolicyListSlot::OutsideEeaProviders)]);

        $paragraphs = [
            'Algunos proveedores que usamos pueden tratar datos fuera del Espacio Económico Europeo ('.$outside.'). Cuando es así, solo lo hacemos con una decisión de adecuación de la Comisión Europea o con las garantías adecuadas del artículo 46 del RGPD.',
            'El servicio de notificaciones de su navegador y el servicio de mapas también pueden tratar datos fuera del Espacio Económico Europeo. No los contrata la asociación y se rigen por sus propias políticas de privacidad.',
            ...($this->usage->measured ? ['{{estadisticas_transferencias}}'] : []),
            ...$this->lines(static fn (PolicyPiecesDTO $pieces): array => $pieces->transfers),
        ];

        return "<h2>9. Transferencias internacionales</h2>\n".implode("\n", array_map(static fn (string $text): string => '<p>'.$text.'</p>', $paragraphs));
    }

    private function rights(): string
    {
        $account = 'Si tiene una cuenta en este sitio web, puede ejercer algunos de estos derechos directamente desde los "Ajustes de la cuenta" (<em>/perfil</em>): con "Descargar mis datos" obtiene una copia de sus datos (derechos de acceso y portabilidad) y con "Darme de baja" solicita la supresión de su cuenta. Esto cierra su cuenta en la web. Al darse de baja, su cuenta se desactiva al momento y se anonimiza cuando termina un plazo de gracia ({{plazo_baja}}). Hasta entonces puede cancelar la baja desde el correo que le enviaremos. Al darse de baja se borra la copia de datos que tuviera.';

        if ($this->slots->has(PolicyListSlot::Places)) {
            $account .= ' Se cancelan sus plazas en '.$this->slots->join(PolicyListSlot::Places).' que no han empezado, y recuperar la cuenta no las devuelve.';
        }

        $account .= ' Lo que debamos conservar puede ser por una obligación legal o por un interés legítimo de la asociación, y en algunos casos puede no tener fecha de fin.';

        foreach ($this->lines(static fn (PolicyPiecesDTO $pieces): array => $pieces->leaving) as $sentence) {
            $account .= ' '.$sentence;
        }

        $account .= ' La copia de sus datos se genera en un archivo que se borra a los 7 días de estar listo.';

        return "<h2>10. Derechos del interesado</h2>\n<p>Como titular de sus datos personales, tiene derecho a:</p>\n".PolicyFixedText::rights()."\n"
            .'<p>'.$account."</p>\n"
            .PolicyFixedText::complaint();
    }

    /**
     * The lines of every module, in the order the core reads them, each said once.
     *
     * @param  callable(PolicyPiecesDTO): list<PolicyLineDTO>  $of
     * @return list<string>
     */
    private function lines(callable $of): array
    {
        $texts = [];

        foreach ($this->modules as $pieces) {
            foreach ($of($pieces) as $line) {
                $texts[] = $line->text;
            }
        }

        return array_values(array_unique($texts));
    }

    /**
     * @param  list<string>  $items
     */
    private function list(array $items): string
    {
        return "<ul>\n".implode('', array_map(static fn (string $item): string => '<li>'.$item."</li>\n", $items))."</ul>\n";
    }

    /**
     * «<strong>Label:</strong> Mientras…» becomes «<strong>Label:</strong> mientras…». An acronym stays as it is.
     */
    private function lowerAfterLabel(string $line): string
    {
        return (string) preg_replace_callback('/^(<strong>[^<]+:<\/strong> )(\p{Lu})(\p{Ll})/u', static fn (array $match): string => $match[1].mb_strtolower($match[2]).$match[3], $line);
    }

    private function capital(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }
}
