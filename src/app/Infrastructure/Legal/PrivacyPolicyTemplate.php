<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

/**
 * The privacy policy the site offers as a starting point (core#1061): the text a form shows when
 * nothing was saved and the one a fresh install is seeded with. The text a site saves is its own:
 * nothing here ever rewrites it. When this text changes in a way people should read again, raise
 * VERSION; sites whose saved text is based on an older version (or on none, before there were
 * versions) get a notice on the legal pages settings, with the differences, and decide.
 *
 * The retention labels ({{plazo_socios}}…, see RetentionLabel) are filled in when the page is shown,
 * with the clauses of `lang/es/legal.php` (`retention`). Those clauses are part of the published text
 * as much as this HTML: PrivacyPolicyTemplateVersionTest ties both to VERSION and fails when either
 * changes without raising it, so a wording fix never reaches a site without its notice.
 */
final class PrivacyPolicyTemplate
{
    public const int VERSION = 1;

    public static function content(): string
    {
        return <<<'HTML'
<h2>1. Normativa aplicable</h2>
<p>La presente política de privacidad se rige por la siguiente normativa:</p>
<ul>
<li>Reglamento (UE) 2016/679 del Parlamento Europeo y del Consejo, de 27 de abril de 2016 (RGPD).</li>
<li>Ley Orgánica 3/2018, de 5 de diciembre, de protección de datos personales y garantía de los derechos digitales (LOPDGDD).</li>
<li>Ley 34/2002, de 11 de julio, de servicios de la sociedad de la información y de comercio electrónico (LSSI-CE).</li>
</ul>

<h2>2. Responsable del tratamiento</h2>
<p><strong>{{nombre}}</strong><br>
CIF/NIF: {{cif}}<br>
Domicilio social: {{direccion}}<br>
Correo electrónico: {{email}}<br>
Teléfono: {{telefono}}<br>
Datos registrales: {{registro}}</p>

<h2>3. Contacto para protección de datos</h2>
<p>Para cualquier cuestión sobre sus datos personales puede escribir a {{email_dpo}}.</p>

<h2>4. Principios aplicados al tratamiento de datos</h2>
<p>En el tratamiento de sus datos personales, aplicamos los siguientes principios conforme al artículo 5 del RGPD:</p>
<ul>
<li><strong>Licitud, lealtad y transparencia:</strong> Tratamos sus datos solo cuando hay una base legal del artículo 6 del RGPD, que indicamos para cada uso. Si la base es su consentimiento, se lo pediremos antes y podrá retirarlo cuando quiera.</li>
<li><strong>Minimización de datos:</strong> Solo solicitaremos los datos estrictamente necesarios para los fines para los que los requerimos.</li>
<li><strong>Limitación del plazo de conservación:</strong> Los datos se mantendrán durante el tiempo estrictamente necesario para los fines del tratamiento.</li>
<li><strong>Integridad y confidencialidad:</strong> Sus datos serán tratados de forma que se garantice una seguridad adecuada, incluida la protección contra el tratamiento no autorizado o ilícito y contra su pérdida, destrucción o daño accidental.</li>
<li><strong>Exactitud:</strong> Los datos serán exactos y, si fuera necesario, actualizados.</li>
</ul>

<h2>5. Para qué usamos sus datos</h2>
<p>Para cada uso indicamos qué datos tratamos y para qué, la base legal, si está obligado a darlos y qué ocurre si no lo hace, y cuánto tiempo los guardamos. Los plazos se detallan en el apartado 7. Algunos usos solo existen si el sitio tiene la función correspondiente, como los socios, el boletín, las encuestas, los torneos, las mesas de juego, las reservas, los contactos de otras organizaciones o los anuncios en otras plataformas.</p>

<h3>Su cuenta en la web</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su nombre, su nombre público, su correo electrónico y su contraseña (que guardamos cifrada), para que pueda crear la cuenta, entrar en {{dominio}} y usar sus servicios. Al crear la cuenta se crea también su perfil, con su nombre público, que ven las demás personas con cuenta. Puede cambiar quién lo ve (cualquier persona, las personas con cuenta, solo los socios) u ocultarlo del todo, desde su perfil. Si lo activa, la configuración del doble factor. Si quiere, también su foto y su biografía. Guardamos además la fecha de su última actividad en la cuenta, para poder avisarle y dar de baja las cuentas que nadie usa.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD), también para su perfil. La foto y la biografía son opcionales y las publica usted con su consentimiento (art. 6.1.a).</li>
<li><strong>Obligatorio:</strong> el nombre, el nombre público, el correo y la contraseña, sí. Sin ellos no podemos crear la cuenta.</li>
<li><strong>Conservación:</strong> mientras la cuenta esté activa, con los plazos del apartado 7.</li>
</ul>

<h3>Inscripciones y reservas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> los datos que le pedimos en el formulario (por ejemplo nombre, correo y teléfono), para gestionar su plaza en eventos, mesas, torneos y reservas, y comunicarnos con usted sobre ellos, además de las anotaciones internas que la asociación pueda hacer sobre su inscripción o su reserva. En algunas actividades puede hacerlo sin cuenta. Si da de baja su cuenta, pueden cancelarse sus inscripciones a actividades próximas y, al anonimizarla, se cancelan sus reservas futuras que no estén ligadas a una actividad.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD).</li>
<li><strong>Obligatorio:</strong> sí, los datos que marcamos como necesarios. Sin ellos no podemos tramitar su inscripción o su reserva.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Socios</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su ficha de socio (número de socio, nombre, apellidos, correo, teléfono, dirección, fecha de nacimiento, tipo de socio, fechas de alta y baja y cuotas) y las notas internas de la asociación sobre su ficha, para gestionar su pertenencia a la asociación. Cuando deja de ser socio, la ficha se bloquea: solo puede consultarla la persona autorizada de la asociación y usted, si pide una copia de sus datos.</li>
<li><strong>Base legal:</strong> ejecución de la relación asociativa (art. 6.1.b RGPD) y cumplimiento de obligaciones legales, como llevar la relación de socios (art. 6.1.c RGPD y art. 14 de la Ley Orgánica 1/2002).</li>
<li><strong>Obligatorio:</strong> el nombre y los apellidos, sí. Sin ellos no podemos darle de alta como socio. Los datos de contacto y la fecha de nacimiento son opcionales.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Mesas de juego y campañas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si el sitio tiene mesas de juego, el nombre, los apellidos, el correo, el teléfono y las notas de quien dirige una mesa o una campaña sin tener cuenta, para mostrar quién dirige y avisarle de lo que pasa en su mesa. Si alguien le invita a una campaña por correo, su correo y el nombre de quien le invita, para enviarle la invitación. La invitación caduca a los 14 días y, si la rechaza, su correo se borra al instante. Para no enviarle invitaciones sin límite, guardamos 30 días una huella de su correo que no permite recuperarlo.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD) para quien dirige. Las invitaciones por correo se envían por el interés legítimo de la asociación en que las personas que lo piden puedan invitar a otras (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> no. Si no quiere, no dirige ni acepta la invitación.</li>
<li><strong>Conservación:</strong> los datos de quien dirige se anonimizan con el plazo de las personas invitadas del apartado 7. Una campaña sin cerrar se considera terminada un año después de su última actividad.</li>
</ul>

<h3>Prevención de inscripciones repetidas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si el sitio tiene torneos o mesas de juego, cuando se inscribe desde la web guardamos una huella de su dirección IP y de su navegador que no permite recuperarlos, para detectar inscripciones repetidas.</li>
<li><strong>Base legal:</strong> interés legítimo en evitar inscripciones duplicadas (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> sí, la web la crea al inscribirse. Sin ella no podemos comprobar que la inscripción no está repetida.</li>
<li><strong>Conservación:</strong> se borra cuando empieza el torneo o termina la mesa.</li>
</ul>

<h3>Contactos de otras organizaciones</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si el sitio lleva un registro de contactos, el nombre, el cargo, el correo, el teléfono y las notas de quien atiende a la asociación en otras organizaciones, como tiendas, proveedores o instituciones, y lo hablado con su organización. Son personas que normalmente no tienen cuenta. Sirve para saber a quién dirigirse y recordar lo que se ha hablado.</li>
<li><strong>Base legal:</strong> interés legítimo de la asociación en relacionarse con otras organizaciones (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> no. La asociación anota los datos profesionales de contacto que la propia persona o su organización facilitan.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Anuncios en otras plataformas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si la asociación lo ha activado, cuando publica un artículo, un evento o una galería puede enviar un anuncio a Telegram, Discord, Slack o WhatsApp con el título, un extracto, el enlace, la imagen y el nombre público de quien lo escribe. Si avisa por WhatsApp, guarda también los teléfonos de quienes quieren recibir esos avisos.</li>
<li><strong>Base legal:</strong> interés legítimo en difundir lo que publica la asociación (art. 6.1.f RGPD) para el nombre del autor, y consentimiento (art. 6.1.a) para quien da su teléfono.</li>
<li><strong>Obligatorio:</strong> no.</li>
<li><strong>Conservación:</strong> lo enviado a una plataforma no se puede retirar desde la web: depende de esa plataforma.</li>
</ul>

<h3>Boletín</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su correo electrónico y su nombre, para enviarle el boletín con las novedades de la asociación. El proveedor del envío anota además su dirección IP, su ubicación aproximada, su idioma y qué correos abre y en qué enlaces pulsa, para demostrar su consentimiento y saber si los correos llegan y se leen. Si marca la casilla del boletín al registrarse, solo se le apunta cuando verifica su correo. Hasta entonces solo guardamos que la marcó, durante 30 días como máximo.</li>
<li><strong>Base legal:</strong> su consentimiento (art. 6.1.a RGPD), que puede retirar cuando quiera.</li>
<li><strong>Obligatorio:</strong> no. Si no nos lo da, no recibirá el boletín.</li>
<li><strong>Conservación:</strong> hasta que se dé de baja del boletín o retire su consentimiento. Al darse de baja, el proveedor guarda su dirección marcada como baja para no volver a escribirle, y la borra del todo cuando se suprimen sus datos. Si da de baja su cuenta, puede seguir recibiéndolo durante el plazo de gracia ({{plazo_baja}}), hasta que la cuenta se anonimiza. Cuando se borran sus datos del proveedor, guardamos hasta 30 días una huella de su correo que no permite recuperarlo, para terminar el borrado.</li>
</ul>

<h3>Encuestas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> sus respuestas y los archivos que suba, para conocer su opinión y mejorar las actividades de la asociación. Si le invitamos a una encuesta sin que tenga cuenta, también el nombre y el correo a los que enviamos la invitación (el correo se borra al cerrar la encuesta) y, hasta que sus datos se anonimicen, una huella de su correo que no permite recuperarlo, para poder localizar sus datos si los pide.</li>
<li><strong>Base legal:</strong> su consentimiento (art. 6.1.a RGPD), que puede retirar cuando quiera. Las invitaciones por correo a quien no tiene cuenta se envían por el interés legítimo de la asociación en consultar a su comunidad (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> no. Si no responde, no pasa nada.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7. Los archivos que suba se borran cuando sus datos se anonimizan o cuando se elimina la encuesta.</li>
</ul>

<h3>Mensajes de contacto</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su nombre, su correo y su mensaje, para poder responderle.</li>
<li><strong>Base legal:</strong> interés legítimo en atender a quien nos escribe (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> los datos del formulario, sí. Sin ellos no podemos responderle.</li>
<li><strong>Conservación:</strong> la web solo envía su mensaje por correo a la asociación y no lo guarda. La asociación lo conservará el tiempo necesario para atender su consulta.</li>
</ul>

<h3>Foro y mensajes privados</h3>
<ul>
<li><strong>Datos y finalidad:</strong> lo que usted escribe y publica, para que pueda participar y hablar con otras personas del sitio.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD).</li>
<li><strong>Obligatorio:</strong> no. Si no participa, no tratamos estos datos.</li>
<li><strong>Conservación:</strong> mientras la cuenta esté activa. Al anonimizarla, lo que publicó en el foro se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas, y sus mensajes privados pierden el texto.</li>
</ul>

<h3>Fotografías</h3>
<ul>
<li><strong>Datos y finalidad:</strong> las fotografías de eventos y actividades en las que usted aparece, para difundir la actividad de la asociación en este sitio.</li>
<li><strong>Base legal:</strong> su consentimiento (art. 6.1.a RGPD) para las fotografías en las que usted es protagonista y, siempre, para las de menores. Las vistas generales de una actividad, en las que aparece de forma accesoria, se publican por el interés legítimo de la asociación en difundir lo que hace (art. 6.1.f RGPD). Puede retirar su consentimiento u oponerse cuando quiera, y retiraremos la fotografía.</li>
<li><strong>Obligatorio:</strong> no. Si no lo autoriza, no publicamos fotografías en las que usted sea protagonista.</li>
<li><strong>Conservación:</strong> hasta que retire su consentimiento, se oponga o pida que se retire la fotografía.</li>
</ul>

<h3>Avisos y notificaciones</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su cuenta y sus preferencias, para avisarle de lo que le afecta (en la web, por correo y, si lo activa, en su navegador).</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD) en los avisos necesarios. Las notificaciones del navegador las activa usted con su consentimiento (art. 6.1.a).</li>
<li><strong>Obligatorio:</strong> los avisos sobre su cuenta y sobre lo que usted ha solicitado o le afecta directamente (inscripciones, reservas, cuotas, suspensiones del foro o la fecha elegida en una encuesta), sí. Los demás puede elegirlos en sus ajustes.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Seguridad y registros</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su dirección IP y el tipo de navegador, que guardamos con su sesión mientras dura, para mantenerla abierta y proteger el sitio de accesos indebidos. Los errores del servidor, que pueden llevar una dirección IP, para detectar fallos.</li>
<li><strong>Base legal:</strong> interés legítimo en la seguridad del sitio (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> sí. Sin ellos el sitio no puede funcionar con seguridad.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Cookies y medición de uso</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su elección sobre las cookies, que guardamos junto con un identificador de visitante, su cuenta si tiene la sesión iniciada, el tipo de navegador y una huella de su dirección IP que no permite recuperarla, para poder demostrar que la dio. Si la asociación mide el uso del sitio, medimos las páginas que visita y algunas acciones, como crear un hilo o apuntarse a una actividad, sin su nombre, su correo ni nada de lo que escribe, salvo lo que busca en el buscador del sitio: ese término se envía en minúsculas y cortado, y solo si no parece un correo, un teléfono, una dirección web ni un código o una clave. Para enlazar las páginas que visita en un mismo día usamos un seudónimo que cambia cada día. Lo acompañamos del tipo de público al que pertenece (visitante, persona con cuenta, socio o equipo de la asociación), pero nunca de su nombre, su correo ni ningún otro dato que la identifique. Para unir esas acciones a su visita pasamos a la herramienta de medición su dirección IP y su navegador, que la herramienta usa para calcular la sesión y el país. En algunas páginas públicas se guarda también una reproducción de la visita, con dónde se pulsa y hasta dónde se baja, con todos los textos y formularios ocultos. Contamos además los errores de la página, sin su mensaje, y qué filtros se usan en los listados, solo con los valores que la web ofrece.</li>
<li><strong>Base legal:</strong> cumplimiento de obligaciones legales, como poder demostrar su consentimiento (art. 6.1.c y art. 7.1 RGPD). La medición de uso se basa en el interés legítimo de mejorar el sitio (art. 6.1.f).</li>
<li><strong>Obligatorio:</strong> no. Puede rechazar las cookies que no sean necesarias, y si su navegador pide no ser rastreado (Do Not Track o Global Privacy Control), no medimos nada.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7. Véase nuestra política de cookies.</li>
</ul>

<h2>6. Categorías de datos personales</h2>
<p>Las categorías de datos que tratamos son:</p>
<ul>
<li><strong>Datos identificativos:</strong> nombre, apellidos, nombre público y número de socio.</li>
<li><strong>Datos de contacto:</strong> correo electrónico, teléfono y dirección postal, también los de las personas de contacto de otras organizaciones.</li>
<li><strong>Datos de socios:</strong> fecha de nacimiento, tipo de socio, fechas de alta y baja, y cuotas.</li>
<li><strong>Lo que usted escribe:</strong> mensajes, publicaciones y respuestas a encuestas.</li>
<li><strong>Datos de imagen:</strong> fotografías de eventos y actividades, y su foto de perfil.</li>
<li><strong>Datos de navegación:</strong> dirección IP, tipo de navegador, huellas de la IP y del navegador que no permiten recuperarlos, sesiones, páginas visitadas y búsquedas, su elección sobre las cookies y sus preferencias de avisos (véase nuestra política de cookies).</li>
<li><strong>Datos de participación:</strong> inscripciones, mesas, torneos y reservas.</li>
<li><strong>Datos de acceso:</strong> contraseña (guardada cifrada), la fecha de su última actividad y, si lo activa, la configuración del doble factor.</li>
<li><strong>Anotaciones de la asociación:</strong> notas internas sobre su ficha de socio, sus inscripciones o sus reservas.</li>
</ul>

<h2>7. Plazo de conservación</h2>
<p>Los datos personales se conservarán mientras se mantenga la relación asociativa o de usuario, y una vez finalizada, durante los plazos legalmente establecidos. En concreto:</p>
<ul>
<li><strong>Datos de socios:</strong> durante la vigencia de la relación asociativa. Al dejar de ser socio, la ficha se bloquea (art. 32 LOPDGDD): deja de aparecer y de usarse, y solo puede consultarla la persona autorizada, para ponerla a disposición de jueces y tribunales, del Ministerio Fiscal o de las administraciones públicas competentes para exigir posibles responsabilidades derivadas del tratamiento. Usted también puede verla si pide una copia de sus datos. Si vuelve a hacerse socio, se recupera. Si usted lo pide, la asociación puede vaciarla antes de tiempo. Conservación tras dejar de ser socio: {{plazo_socios}}.</li>
<li><strong>Datos de usuarios web:</strong> {{plazo_inactividad}}.</li>
<li><strong>Datos de personas invitadas</strong> (quienes se inscriben en una actividad o responden a una encuesta sin tener cuenta): {{plazo_invitados}}.</li>
<li><strong>Contactos de otras organizaciones:</strong> mientras la organización esté activa. Si se archiva, {{plazo_contactos}} después de archivarla, de la última anotación de su historial o de la última persona añadida, lo que sea más reciente. La organización y sus acuerdos se conservan.</li>
<li>Datos fiscales y contables: 6 años conforme al Código de Comercio.</li>
<li>Inscripciones, reservas y respuestas a encuestas de quien tiene cuenta: mientras la cuenta exista. Al anonimizarla, quedan sin datos que identifiquen a la persona.</li>
<li>Imágenes y fotografías: hasta que la persona retire su consentimiento, se oponga o pida que se retire la fotografía.</li>
<li>Avisos en la web: se borran a los 90 días si están leídos y a los 180 si no lo están. La suscripción a las notificaciones del navegador se borra si no se usa durante 90 días.</li>
<li>Sesiones: caducan tras un periodo de inactividad.</li>
<li>Copia de sus datos que usted pide con "Descargar mis datos": el archivo se guarda 7 días.</li>
<li>Registros técnicos: la aplicación no guarda un registro de los accesos. Los errores del servidor pueden llevar una dirección IP y se borran, como máximo, a los 14 días.</li>
<li>Medición de uso, incluidas las reproducciones de visitas: 25 meses.</li>
<li>Registro de los correos que le enviamos (destinatario, asunto y estado de cada uno): {{plazo_correos}}. Si se anonimiza su cuenta, su dirección verificada actual se quita del registro enseguida y las anteriores desaparecen al cumplirse ese plazo.</li>
<li>Registro de su elección sobre las cookies: mientras su elección valga y, después, {{plazo_cookies}}.</li>
<li>Copias de seguridad: lo que se borra puede seguir en ellas hasta que se renuevan.</li>
</ul>

<h2>8. Destinatarios de los datos</h2>
<p>Sus datos los reciben:</p>
<ul>
<li>Las administraciones públicas, cuando así lo exija la normativa vigente.</li>
<li>Los proveedores que tratan los datos por encargo nuestro, con el contrato que exige el artículo 28 del RGPD: alojamiento y servidores, envío de correo, almacenamiento de imágenes, medición de uso (si la asociación la tiene activada) y, si está suscrito, envío del boletín.</li>
<li>El servicio de notificaciones que elige su navegador, si activa las notificaciones del navegador. Solo recibe un identificador del aviso, nunca su contenido.</li>
<li>El servicio de mapas, que recibe la dirección IP de quien abre la página "Nosotros" cuando la asociación ha indicado su ubicación, porque el mapa se carga solo, sin pulsar nada.</li>
<li>Las plataformas de anuncios (Telegram, Discord, Slack o WhatsApp), si la asociación las usa, que reciben el nombre público de quien escribe lo que se anuncia.</li>
<li>Las demás personas del sitio, que ven lo que usted publica y su perfil, según lo que tenga elegido.</li>
</ul>

<h2>9. Transferencias internacionales</h2>
<p>Algunos proveedores que usamos pueden tratar datos fuera del Espacio Económico Europeo (alojamiento de imágenes, envío de correo y envío del boletín). Cuando es así, solo lo hacemos con una decisión de adecuación de la Comisión Europea o con las garantías adecuadas del artículo 46 del RGPD.</p>
<p>El servicio de notificaciones de su navegador y el servicio de mapas también pueden tratar datos fuera del Espacio Económico Europeo. No los contrata la asociación y se rigen por sus propias políticas de privacidad.</p>
<p>Si la asociación publica anuncios en otras plataformas, estas también pueden tratar el nombre público del autor fuera del Espacio Económico Europeo y se rigen por sus propias políticas de privacidad.</p>

<h2>10. Derechos del interesado</h2>
<p>Como titular de sus datos personales, tiene derecho a:</p>
<ul>
<li><strong>Derecho de acceso:</strong> conocer si estamos tratando sus datos y, en tal caso, obtener una copia de los mismos.</li>
<li><strong>Derecho de rectificación:</strong> solicitar la corrección de datos inexactos o completar los que sean incompletos.</li>
<li><strong>Derecho de supresión:</strong> solicitar la eliminación de sus datos cuando, entre otros motivos, ya no sean necesarios para los fines para los que fueron recogidos.</li>
<li><strong>Derecho a la portabilidad:</strong> recibir los datos que nos haya proporcionado en un formato estructurado y de uso común.</li>
<li><strong>Derecho de limitación del tratamiento:</strong> solicitar la limitación del tratamiento de sus datos en determinadas circunstancias.</li>
<li><strong>Derecho de oposición:</strong> oponerse al tratamiento de sus datos por motivos relacionados con su situación particular.</li>
<li><strong>Derecho a no ser objeto de decisiones automatizadas:</strong> no ser objeto de decisiones basadas únicamente en el tratamiento automatizado, incluida la elaboración de perfiles.</li>
<li><strong>Derecho a retirar el consentimiento:</strong> retirar el consentimiento prestado en cualquier momento, sin que ello afecte a la licitud del tratamiento basado en el consentimiento previo a su retirada.</li>
</ul>
<p>Para ejercer cualquiera de estos derechos, puede dirigirse a {{email_dpo}} indicando el derecho que desea ejercer. Si tenemos dudas razonables sobre su identidad, podremos pedirle información adicional para confirmarla.</p>
<p>Si tiene una cuenta en este sitio web, puede ejercer algunos de estos derechos directamente desde los "Ajustes de la cuenta" (<em>/perfil</em>): con "Descargar mis datos" obtiene una copia de los datos que tenemos sobre usted (derechos de acceso y portabilidad) y con "Darme de baja" solicita la supresión de su cuenta. Esto cierra su cuenta en la web. No es la baja como socio: para eso, escriba a la asociación. Al darse de baja, su cuenta se desactiva al momento y se anonimiza cuando termina un plazo de gracia ({{plazo_baja}}). Hasta entonces puede cancelar la baja desde el correo que le enviaremos. Al darse de baja se cancelan sus inscripciones a actividades próximas y se borra la copia de datos que tuviera. Lo que debamos conservar puede ser por una obligación legal o por un interés legítimo de la asociación, y en algunos casos puede no tener fecha de fin. Si es por ley, se bloquea y no se anonimiza hasta que termine su plazo legal. La copia de sus datos se genera en un archivo que está disponible 7 días.</p>
<p>Asimismo, le informamos de su derecho a presentar una reclamación ante la Agencia Española de Protección de Datos (AEPD), con sede en C/ Jorge Juan, 6, 28001 Madrid, si considera que el tratamiento de sus datos no se ajusta a la normativa vigente. Sitio web: <em>www.aepd.es</em></p>

<h2>11. Protección de menores</h2>
<p>Conforme al artículo 7 de la LOPDGDD, el tratamiento de datos personales de menores de 14 años requerirá el consentimiento de sus padres o tutores legales. La asociación no recopilará intencionadamente datos de menores de 14 años sin el consentimiento verificable de sus padres o tutores. A partir de los 14 años, el propio menor puede dar su consentimiento.</p>

<h2>12. Medidas de seguridad</h2>
<p>Hemos adoptado las medidas técnicas y organizativas apropiadas para garantizar un nivel de seguridad adecuado al riesgo, conforme al artículo 32 del RGPD, incluyendo entre otras:</p>
<ul>
<li>Cifrado de las comunicaciones mediante protocolo SSL/TLS.</li>
<li>Control de acceso a los datos mediante credenciales seguras.</li>
<li>Copias de seguridad periódicas.</li>
<li>Revisiones periódicas de los sistemas de información.</li>
</ul>

<h2>13. Modificaciones de la política de privacidad</h2>
<p>Nos reservamos el derecho de modificar la presente política de privacidad para adaptarla a novedades legislativas o jurisprudenciales. En tales supuestos, se anunciarán en esta página los cambios introducidos. Los plazos de conservación del apartado 7 se actualizan en esta página en el momento en que cambian.</p>
HTML;
    }
}
