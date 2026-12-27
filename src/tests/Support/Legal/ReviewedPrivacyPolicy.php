<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

/**
 * The privacy policy as it was reviewed, whole, for a site with every module. It was the template sites started from
 * until the policy was put together from the modules (core#1286); what the code writes now is compared with it,
 * sentence by sentence, in PrivacyPolicyAssemblerReviewedTextTest, which lists every change made since.
 */
final class ReviewedPrivacyPolicy
{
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
<p>Para cada uso indicamos qué datos tratamos y para qué, la base legal, si está obligado a darlos y qué ocurre si no lo hace, y cuánto tiempo los guardamos. Los plazos se detallan en el apartado 7. Algunos usos solo existen si el sitio tiene la función correspondiente, como los socios, el boletín, las encuestas, los torneos, las mesas de juego, las reservas, el foro, los mensajes privados, las cookies, los contactos de otras organizaciones o los anuncios en otras plataformas.</p>

<h3>Su cuenta en la web</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su nombre, su nombre público, su correo electrónico y su contraseña (que guardamos de forma que nadie puede leerla), para que pueda crear la cuenta, entrar en {{dominio}} y usar sus servicios. Al crear la cuenta se crea también su perfil, con su nombre público, que ven las demás personas con cuenta. Puede cambiar quién lo ve (cualquier persona, las personas con cuenta, solo los socios) u ocultarlo del todo, desde su perfil. Si lo activa, la configuración del doble factor. Si quiere, también su foto, una imagen de cabecera y su biografía. Guardamos además la fecha de su última actividad en la cuenta, para poder avisarle y dar de baja las cuentas que nadie usa.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD), también para su perfil. La foto, la imagen de cabecera y la biografía son opcionales y las publica usted con su consentimiento (art. 6.1.a). Si muestra que es socio, también es voluntario. Guardamos además las direcciones anteriores de su perfil, para que nadie más las use, y tras anonimizar la cuenta queda una huella de ellas, sin fecha de fin. También el correo nuevo que esté pendiente de confirmar y, si pide restablecer la contraseña, su correo hasta la limpieza diaria. La fecha de su última actividad se guarda por el interés legítimo de la asociación en no conservar datos de cuentas que nadie usa (art. 6.1.f).</li>
<li><strong>Obligatorio:</strong> el nombre, el nombre público, el correo y la contraseña, sí. Sin ellos no podemos crear la cuenta.</li>
<li><strong>Conservación:</strong> mientras la cuenta esté activa, con los plazos del apartado 7.</li>
</ul>

<h3>Inscripciones y reservas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> los datos que le pedimos en el formulario (por ejemplo nombre, correo y teléfono), para gestionar su plaza en eventos, mesas, torneos y reservas, y comunicarnos con usted sobre ellos, además de las anotaciones internas que la asociación pueda hacer sobre su inscripción o su reserva. En torneos, también los resultados que comunica o disputa. Quien organiza una actividad puede indicar un correo para recibir sus avisos. En algunas actividades puede hacerlo sin cuenta. Si da de baja su cuenta, se cancelan sus plazas en eventos, mesas y torneos que no han empezado, y recuperar la cuenta no las devuelve. También sale de las campañas que no han terminado y se retira su solicitud pendiente. Al anonimizar la cuenta se cancelan sus reservas futuras que no estén ligadas a una actividad.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD). El historial de cambios de una inscripción en una mesa y el correo de avisos de quien organiza se guardan por interés legítimo (art. 6.1.f).</li>
<li><strong>Obligatorio:</strong> sí, los datos que marcamos como necesarios. Sin ellos no podemos tramitar su inscripción o su reserva.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Socios</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su ficha de socio (número de socio, nombre, apellidos, correo, teléfono, dirección, fecha de nacimiento, tipo de socio, fechas de alta y baja y cuotas, con la forma y la referencia del pago y sus notas) y las notas internas de la asociación sobre su ficha, para gestionar su pertenencia a la asociación. Cuando deja de ser socio, la ficha se bloquea: solo puede consultarla la persona autorizada de la asociación y usted, si pide una copia de sus datos.</li>
<li><strong>Base legal:</strong> ejecución de la relación asociativa (art. 6.1.b RGPD) y cumplimiento de obligaciones legales, como llevar la relación de socios (art. 6.1.c RGPD y art. 14 de la Ley Orgánica 1/2002).</li>
<li><strong>Obligatorio:</strong> el nombre y los apellidos, sí. Sin ellos no podemos darle de alta como socio. Los datos de contacto y la fecha de nacimiento son opcionales.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Mesas de juego y campañas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si el sitio tiene mesas de juego, el nombre, los apellidos, el correo, el teléfono y las notas de quien dirige una mesa o una campaña sin tener cuenta, para mostrar quién dirige y avisarle de lo que pasa en su mesa. Si alguien le invita a una campaña por correo, su correo y el nombre de quien le invita, para enviarle la invitación. La invitación caduca a los 14 días y, si la rechaza, su correo se borra al instante. Para no enviarle invitaciones sin límite, guardamos 30 días una huella de su correo que por sí sola no permite recuperarlo. Si pide unirse a una campaña, guardamos su solicitud y el mensaje que escriba, para que la dirección decida. Si crea o propone una mesa o una campaña con su cuenta, guardamos sus textos, las notas de la revisión y el correo donde quiere recibir los avisos.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD) para quien dirige. Las invitaciones por correo se envían por el interés legítimo de la asociación en que las personas que lo piden puedan invitar a otras (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> no. Si no quiere, no dirige ni acepta la invitación.</li>
<li><strong>Conservación:</strong> los datos de quien dirige siguen lo indicado para las personas invitadas en el apartado 7. Una campaña sin cerrar se considera terminada un año después de su última actividad. Las solicitudes para unirse a una campaña se conservan mientras exista la cuenta. El historial de cambios de cada inscripción en una mesa se borra 12 meses después de la mesa.</li>
</ul>

<h3>Prevención de inscripciones repetidas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si el sitio tiene torneos o mesas de juego, cuando se inscribe desde la web guardamos una huella de su dirección IP y de su navegador que por sí sola no permite recuperarlos, para detectar inscripciones repetidas.</li>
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
<li><strong>Datos y finalidad:</strong> si la asociación lo ha activado, puede enviar un anuncio a Telegram, Discord, Slack o WhatsApp cuando publica un artículo, un evento o una galería, abre una encuesta general o se crea un tema del foro en una categoría que ella elija. El anuncio lleva el título, un extracto, el enlace y, a veces, la imagen. En las encuestas y los temas del foro el extracto es de lo que se ha escrito, sin el nombre de quien lo escribe. Solo los artículos llevan el nombre público del autor. Si avisa por WhatsApp, guarda también los teléfonos de quienes quieren recibir esos avisos, y WhatsApp recibe además ese teléfono.</li>
<li><strong>Base legal:</strong> interés legítimo en difundir lo que publica la asociación (art. 6.1.f RGPD) para el nombre del autor y los extractos, y consentimiento (art. 6.1.a) para quien da su teléfono. Para las imágenes, lo indicado en "Fotografías".</li>
<li><strong>Obligatorio:</strong> no.</li>
<li><strong>Conservación:</strong> lo enviado a una plataforma no se puede retirar desde la web: hay que borrarlo en esa plataforma. Los teléfonos de WhatsApp se guardan hasta que la persona pide que se quiten.</li>
</ul>

<h3>Logros</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si el sitio tiene logros, las actividades en las que participa (con su papel y la fecha), los logros, los puntos y los retos que consigue, y los reconocimientos que da o recibe de otras personas, para calcular sus logros. Las demás personas ven sus logros con el mes en que los consiguió y sus totales, nunca la actividad concreta. Puede ocultar sus logros y salir de la clasificación.</li>
<li><strong>Base legal:</strong> interés legítimo de la asociación en reconocer la participación (art. 6.1.f RGPD). Para anunciar los logros poco frecuentes hace falta su consentimiento (art. 6.1.a), que viene desactivado.</li>
<li><strong>Obligatorio:</strong> no.</li>
<li><strong>Conservación:</strong> mientras exista la cuenta. Al anonimizarla se borran.</li>
</ul>

<h3>Portal de transparencia</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si el sitio tiene portal de transparencia, las solicitudes de documentación o información a la junta y su respuesta, las propuestas para el orden del día y su respuesta, y el nombre, el cargo y las fechas de quienes forman la junta. Los cargos los ven los socios o cualquiera, según decida la asociación. Las solicitudes y las propuestas nunca son públicas. Guardamos quién respondió cada solicitud o propuesta, y solo lo ve quien gestiona el portal. Los documentos del portal, como las actas, pueden nombrar a personas.</li>
<li><strong>Base legal:</strong> obligación legal de atender el derecho de los socios a la información (art. 6.1.c RGPD) para las solicitudes, ejecución de la relación asociativa (art. 6.1.b) para las propuestas e interés legítimo en informar de quién forma la junta (art. 6.1.f) para los cargos.</li>
<li><strong>Obligatorio:</strong> no. Solo si quiere pedir o proponer algo.</li>
<li><strong>Conservación:</strong> las solicitudes y las propuestas, mientras exista la cuenta. El nombre de un cargo ligado a una cuenta anonimizada se borra cuando pasa el plazo de los socios desde que lo dejó, salvo que la asociación haya desactivado ese plazo. Si el cargo no estaba ligado a una cuenta, hay que pedir que se borre.</li>
</ul>

<h3>Propuestas y ventanas emergentes</h3>
<ul>
<li><strong>Datos y finalidad:</strong> si propone un evento o un artículo, su propuesta, las notas de la revisión y lo que escriba al pedirla. Si el sitio tiene ventanas emergentes, cuáles ha visto o cerrado, para no volver a mostrárselas en otro dispositivo.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD) para las propuestas e interés legítimo en no molestarle con lo ya visto (art. 6.1.f) para las ventanas.</li>
<li><strong>Obligatorio:</strong> no.</li>
<li><strong>Conservación:</strong> las propuestas rechazadas se conservan {{plazo_propuestas}} y después se borran. Lo que se publica sigue en la web. Las ventanas vistas, mientras exista la cuenta.</li>
</ul>

<h3>Convivencia y moderación</h3>
<ul>
<li><strong>Datos y finalidad:</strong> las denuncias de mensajes privados o del foro, con su motivo y una nota (en los mensajes privados, también una copia del mensaje y de los cercanos), las retiradas temporales de la mensajería o del foro y las decisiones de la moderación con su motivo, para mantener la convivencia y poder revisar esas decisiones. Si la administración desactiva su cuenta y le comunica el motivo, también lo guardamos.</li>
<li><strong>Base legal:</strong> interés legítimo en la convivencia del sitio (art. 6.1.f RGPD), también para las denuncias de mensajes privados.</li>
<li><strong>Obligatorio:</strong> no. Solo si denuncia o si hay que moderar lo que hace.</li>
<li><strong>Conservación:</strong> las denuncias de mensajes privados y las retiradas de la mensajería se borran 180 días después de resolverse o terminar. El motivo de un mensaje ocultado se guarda mientras exista el mensaje, y el de una cuenta desactivada, mientras siga desactivada. Los dos se borran al anonimizar la cuenta. El registro de la moderación del foro, {{plazo_registros}}. Las denuncias del foro cuentan desde que se resuelven y las suspensiones desde que terminan. No se borran una denuncia abierta, una suspensión en vigor ni la última entrada que explica por qué algo sigue oculto. Al anonimizar la cuenta se quitan los motivos de lo que se decidió sobre ella y queda qué se hizo y cuándo, sin su nombre.</li>
</ul>

<h3>Peticiones sobre sus datos</h3>
<ul>
<li><strong>Datos y finalidad:</strong> cuando la administración atiende una petición suya sobre sus datos, por ejemplo entregarle una copia o borrarlos, guardamos qué se hizo, qué día y quién de la administración lo atendió, una huella de su correo que por sí sola no permite recuperarlo y, si tenía cuenta, su identificador. No guardamos el correo ni el resto de sus datos. Sirve para poder demostrar que se atendió su petición.</li>
<li><strong>Base legal:</strong> obligación legal de poder demostrar el cumplimiento del tratamiento (art. 6.1.c y art. 5.2 RGPD).</li>
<li><strong>Obligatorio:</strong> no. Solo existe si usted hace una petición.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Historial de roles y accesos de la administración</h3>
<ul>
<li><strong>Datos y finalidad:</strong> los roles de cada cuenta y su historial, y los accesos de la administración para ver la web como otra cuenta, con la IP y el navegador de quien accede. Sirve para saber quién tuvo cada rol y quién entró como otra persona, y para resolver problemas.</li>
<li><strong>Base legal:</strong> ejecución del servicio (art. 6.1.b RGPD) para los roles que tiene e interés legítimo en la seguridad del sitio (art. 6.1.f) para su historial y los accesos.</li>
<li><strong>Obligatorio:</strong> sí.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Quién gestiona cada cosa</h3>
<ul>
<li><strong>Datos y finalidad:</strong> quién creó o cambió cada cosa que se gestiona en la web, como el inventario, los contactos, los eventos, las páginas legales, los torneos o las encuestas, para saber quién hizo cada cambio. Si el sitio lleva la contabilidad de la asociación, sus anotaciones pueden incluir el nombre de quien paga o cobra, la identificación fiscal de quien emite una factura y el nombre de quien las hizo.</li>
<li><strong>Base legal:</strong> interés legítimo en el control de los cambios (art. 6.1.f RGPD). La contabilidad se lleva por obligación legal (art. 6.1.c).</li>
<li><strong>Obligatorio:</strong> sí para quien gestiona la web.</li>
<li><strong>Conservación:</strong> mientras exista lo que se gestiona. Al anonimizar la cuenta, deja de llevar su nombre. La contabilidad es distinta: sus anotaciones se conservan lo que obliga la ley, aunque se anonimice la cuenta, y siguen llevando el nombre de quien paga o cobra.</li>
</ul>

<h3>Boletín</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su correo electrónico y, si nos lo da, su nombre, para enviarle el boletín con las novedades de la asociación. Si se suscribe desde su cuenta o al registrarse, el nombre es su nombre público. Si no tiene, solo se envía su correo. El proveedor del envío anota además su dirección IP, su ubicación aproximada, su idioma y qué correos abre y en qué enlaces pulsa, para demostrar su consentimiento y saber si los correos llegan y se leen. Si marca la casilla del boletín al registrarse, solo se le apunta cuando verifica su correo. Hasta entonces solo guardamos que la marcó, durante 30 días como máximo.</li>
<li><strong>Base legal:</strong> su consentimiento (art. 6.1.a RGPD), que puede retirar cuando quiera.</li>
<li><strong>Obligatorio:</strong> no. Si no nos da su correo, no recibirá el boletín.</li>
<li><strong>Conservación:</strong> hasta que se dé de baja del boletín o retire su consentimiento. Al darse de baja, el proveedor guarda su dirección marcada como baja para no volver a escribirle, y la borra del todo cuando se suprimen sus datos. Si da de baja su cuenta, puede seguir recibiéndolo durante el plazo de gracia ({{plazo_baja}}), hasta que la cuenta se anonimiza. Mientras el proveedor termina de borrar sus datos, guardamos un identificador de su correo cifrado. Después, durante 30 días, guardamos una huella que por sí sola no permite recuperar el correo, para no volver a apuntarle por error.</li>
</ul>

<h3>Encuestas</h3>
<ul>
<li><strong>Datos y finalidad:</strong> sus respuestas y los archivos que suba, para conocer su opinión y mejorar las actividades de la asociación. Si pide el enlace público de una encuesta, también su correo. Si le invitamos a una encuesta sin que tenga cuenta, también el nombre y el correo a los que enviamos la invitación (el correo se borra al cerrar la encuesta) y, hasta que sus datos se anonimicen, una huella de su correo que por sí sola no permite recuperarlo, para poder localizar sus datos si los pide.</li>
<li><strong>Base legal:</strong> su consentimiento (art. 6.1.a RGPD), que puede retirar cuando quiera. Las invitaciones por correo a quien no tiene cuenta se envían por el interés legítimo de la asociación en consultar a su comunidad (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> no. Si no responde, no pasa nada. En las encuestas anónimas el sitio apunta que ha respondido, sin relacionarlo con sus respuestas.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7. Los archivos que suba se borran cuando sus datos se anonimizan o cuando se elimina la encuesta. Si la encuesta no tiene fecha de cierre, se considera terminada para cada persona invitada un año después de su última respuesta o del último correo que se le envió. Si pide el borrado con la encuesta abierta, puede quedar una huella de su correo para que no responda dos veces, hasta que la encuesta se cierra o, si no se cierra, hasta que termina y pasa el plazo. Las respuestas de las encuestas anónimas no se pueden relacionar con nadie, así que no se incluyen en la copia de sus datos ni se pueden borrar.</li>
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
<li><strong>Datos y finalidad:</strong> lo que usted escribe y publica, para que pueda participar y hablar con otras personas del sitio. Si el sitio tiene foro, también sus personajes, sus "me gusta", lo que sigue y hasta dónde ha leído, y lo que se decide al moderar. Los mensajes privados solo los ven quienes participan en la conversación. Si alguien denuncia un mensaje, la moderación ve una copia de ese mensaje y de los cercanos.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD).</li>
<li><strong>Obligatorio:</strong> no. Si no participa, no tratamos estos datos.</li>
<li><strong>Conservación:</strong> mientras la cuenta esté activa. Los mensajes que usted borra en el foro se vacían a los 30 días, y en los mensajes privados pierden el texto al momento. Al anonimizarla, lo que publicó en el foro se conserva sin su nombre, para no dejar huecos en las conversaciones de otras personas, y sus mensajes privados pierden el texto.</li>
</ul>

<h3>Fotografías</h3>
<ul>
<li><strong>Datos y finalidad:</strong> las fotografías de eventos y actividades en las que usted aparece, para difundir la actividad de la asociación en este sitio. Pueden publicarse también en los canales de la asociación en otras plataformas.</li>
<li><strong>Base legal:</strong> su consentimiento (art. 6.1.a RGPD) para las fotografías en las que usted es protagonista y, siempre, para las de menores. Las vistas generales de una actividad, en las que aparece de forma accesoria, se publican por el interés legítimo de la asociación en difundir lo que hace (art. 6.1.f RGPD). Puede retirar su consentimiento u oponerse cuando quiera, y retiraremos la fotografía.</li>
<li><strong>Obligatorio:</strong> no. Si no lo autoriza, no publicamos fotografías en las que usted sea protagonista.</li>
<li><strong>Conservación:</strong> hasta que retire su consentimiento, se oponga o pida que se retire la fotografía.</li>
</ul>

<h3>Avisos y notificaciones</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su cuenta y sus preferencias, para avisarle de lo que le afecta (en la web, por correo y, si lo activa, en su navegador). Guardamos también un registro de los correos que le enviamos (destinatario, asunto y estado de cada uno), y, si falla, el motivo del fallo, para saber si llegan y resolver los fallos. Si lo activa, guardamos también los datos de su navegador para los avisos en él. Sus preferencias de correo, las pausas y los temas que silencie se guardan para respetar lo que usted elige.</li>
<li><strong>Base legal:</strong> ejecución del servicio que usted solicita (art. 6.1.b RGPD) en los avisos necesarios. Las notificaciones del navegador las activa usted con su consentimiento (art. 6.1.a). Los correos opcionales se envían por el interés legítimo de la asociación en informarle de lo que le puede interesar (art. 6.1.f), y puede desactivarlos cuando quiera. Sus preferencias se guardan para prestarle el servicio como usted lo elige (art. 6.1.b). El registro de correos se guarda por interés legítimo en que los correos lleguen (art. 6.1.f).</li>
<li><strong>Obligatorio:</strong> los avisos sobre su cuenta y sobre lo que usted ha solicitado o le afecta directamente (inscripciones, reservas, cuotas, suspensiones del foro o la fecha elegida en una encuesta), sí. Los demás puede elegirlos en sus ajustes.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Seguridad y registros</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su dirección IP y el tipo de navegador, que guardamos con su sesión mientras dura, para mantenerla abierta y proteger el sitio de accesos indebidos. Los errores del servidor, que pueden llevar una dirección IP, para detectar fallos. Para frenar abusos, la web cuenta durante unos minutos u horas los intentos que hace cada dirección IP.</li>
<li><strong>Base legal:</strong> interés legítimo en la seguridad del sitio (art. 6.1.f RGPD).</li>
<li><strong>Obligatorio:</strong> sí. Sin ellos el sitio no puede funcionar con seguridad.</li>
<li><strong>Conservación:</strong> la indicada en el apartado 7.</li>
</ul>

<h3>Cookies y medición de uso</h3>
<ul>
<li><strong>Datos y finalidad:</strong> su elección sobre las cookies, que guardamos junto con un identificador de visitante, su cuenta si tiene la sesión iniciada, los datos de su navegador y una huella de su dirección IP que por sí sola no permite recuperarla, para poder demostrar que la dio. Si la asociación mide el uso del sitio, medimos las visitas y algunas acciones sin su nombre, su correo ni nada de lo que escribe, salvo lo que busca en el buscador del sitio. Lo que se mide y cómo está en el apartado 13.</li>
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
<li><strong>Datos de navegación:</strong> dirección IP, tipo de navegador, huellas de la IP y del navegador que por sí solas no permiten recuperarlos, sesiones, páginas visitadas y búsquedas, su elección sobre las cookies y sus preferencias de avisos (véase nuestra política de cookies).</li>
<li><strong>Datos de participación:</strong> inscripciones, mesas, torneos y reservas.</li>
<li><strong>Datos de acceso:</strong> contraseña (guardada de forma que nadie puede leerla), la fecha de su última actividad y, si lo activa, la configuración del doble factor.</li>
<li><strong>Anotaciones de la asociación:</strong> notas internas sobre su ficha de socio, sus inscripciones o sus reservas.</li>
</ul>

<h2>7. Plazo de conservación</h2>
<p>Los datos personales se conservarán mientras se mantenga la relación asociativa o de usuario, y una vez finalizada, durante los plazos legalmente establecidos. En concreto:</p>
<ul>
<li><strong>Datos de socios:</strong> durante la vigencia de la relación asociativa. Al dejar de ser socio, la ficha se bloquea (art. 32 LOPDGDD): deja de aparecer y de usarse, y solo puede consultarla la persona autorizada, para ponerla a disposición de jueces y tribunales, del Ministerio Fiscal o de las administraciones públicas competentes para exigir posibles responsabilidades derivadas del tratamiento. Usted también puede verla si pide una copia de sus datos. Si vuelve a hacerse socio, se recupera, siempre que no se haya anonimizado. Si usted lo pide, la asociación puede vaciarla antes de tiempo. Conservación tras dejar de ser socio: {{plazo_socios}}.</li>
<li><strong>Datos de usuarios web:</strong> {{plazo_inactividad}}.</li>
<li><strong>Datos de personas invitadas</strong> (quienes se inscriben en una actividad o responden a una encuesta sin tener cuenta): {{plazo_invitados}}.</li>
<li><strong>Contactos de otras organizaciones:</strong> mientras la organización esté activa. Si se archiva, durante {{plazo_contactos}} desde que se archiva, desde la última anotación de su historial o desde la última persona añadida, lo que sea más reciente. Después se borran esas personas. La organización y sus acuerdos se conservan.</li>
<li>Datos fiscales y contables: mientras hagan falta para justificar las cuentas, una subvención o una deuda.</li>
<li>Logros, solicitudes y propuestas al portal de transparencia y ventanas emergentes vistas: mientras exista la cuenta. Las propuestas de eventos y artículos rechazadas se conservan {{plazo_propuestas}} y después se borran.</li>
<li>Denuncias de mensajes privados y retiradas de la mensajería: 180 días después de resolverse o terminar. Quién creó o cambió cada cosa que se gestiona: mientras exista, sin su nombre tras anonimizar la cuenta.</li>
<li>El motivo de un mensaje privado ocultado: mientras exista el mensaje. El de una cuenta desactivada: mientras siga desactivada. Los dos se borran al anonimizar la cuenta.</li>
<li>Historial de roles, accesos de la administración como otra cuenta y registro de la moderación del foro: {{plazo_registros}}. De un rol que la persona sigue teniendo se conserva la entrada que lo explica. Los accesos cuentan desde que terminan. Las denuncias del foro, desde que se resuelven, y las suspensiones, desde que terminan.</li>
<li>Inscripciones, reservas y respuestas a encuestas de quien tiene cuenta: mientras la cuenta exista. Al anonimizarla, quedan sin datos que identifiquen a la persona.</li>
<li>Imágenes y fotografías: hasta que la persona retire su consentimiento, se oponga o pida que se retire la fotografía.</li>
<li>Avisos en la web: se borran a los 90 días si están leídos y a los 180 si no lo están. La suscripción a las notificaciones del navegador se borra si no se usa durante 90 días.</li>
<li>Conversaciones de mensajes privados ligadas a una actividad: se borran 180 días después de cerrarse.</li>
<li>Sesiones: caducan tras un periodo de inactividad. Si elige "Recordarme", su navegador conserva un identificador hasta que cierre sesión o caduque.</li>
<li>Copia de sus datos que usted pide con "Descargar mis datos": el archivo y la fecha en que la pidió se borran a los 7 días de estar lista.</li>
<li>Registros técnicos: la aplicación no guarda un registro de los accesos. Los errores del servidor pueden llevar una dirección IP y se borran, como máximo, a los 14 días. Si la asociación activa el registro de los accesos que bloquea por ser de robots, ese registro también lleva la dirección IP y se borra en el mismo plazo.</li>
<li>{{estadisticas_conservacion}}</li>
<li>Registro de los correos que le enviamos (destinatario, asunto y estado de cada uno): durante {{plazo_correos}}. Si se anonimiza su cuenta, su dirección verificada actual se quita del registro enseguida y las anteriores desaparecen al cumplirse ese plazo.</li>
<li>Registro de las peticiones sobre sus datos que ha atendido la administración: durante {{plazo_peticiones}} desde que se atienden.</li>
<li>Registro de su elección sobre las cookies: mientras su elección valga y, después, durante {{plazo_cookies}}.</li>
<li>Copias de seguridad: lo que se borra puede seguir en ellas hasta que se renuevan.</li>
</ul>

<h2>8. Destinatarios de los datos</h2>
<p>Sus datos los reciben:</p>
<ul>
<li>Las administraciones públicas, cuando así lo exija la normativa vigente.</li>
<li>Los proveedores que tratan los datos por encargo nuestro, con el contrato que exige el artículo 28 del RGPD: alojamiento y servidores, envío de correo, almacenamiento de imágenes, medición de uso (si la asociación la tiene activada) y, si está suscrito, envío del boletín.</li>
<li>El servicio de notificaciones que elige su navegador, si activa las notificaciones del navegador. Solo recibe un identificador del aviso, nunca su contenido.</li>
<li>El servicio de mapas, que recibe la dirección IP de quien abre la página "Nosotros" cuando la asociación ha indicado su ubicación, porque el mapa se carga solo, sin pulsar nada.</li>
<li>{{estadisticas_proveedor}}</li>
<li>Las plataformas de anuncios (Telegram, Discord, Slack o WhatsApp), si la asociación las usa, que reciben lo que se anuncia y, en los artículos, el nombre público del autor.</li>
<li>Los servicios de contenido incrustado en el foro (YouTube, Vimeo, Twitch, Reddit, X, Bluesky, Instagram o TikTok), solo si usted carga ese contenido o ha aceptado sus cookies. Reciben su dirección IP.</li>
<li>Las demás personas del sitio, que ven lo que usted publica y su perfil, según lo que tenga elegido. Si participa en un torneo, cualquiera puede ver su nombre público en la lista de inscritos (si el torneo la muestra), en las rondas con sus resultados y en la clasificación. Si se inscribió sin cuenta, sale el nombre que dio. Si dirige una mesa o una campaña, cualquiera puede ver su nombre público, salvo que elija no mostrarlo. Si dirige sin tener cuenta, sale el nombre que nos dieron, salvo que se indicara no mostrarlo.</li>
</ul>

<h2>9. Transferencias internacionales</h2>
<p>Algunos proveedores que usamos pueden tratar datos fuera del Espacio Económico Europeo (alojamiento de imágenes, envío de correo y envío del boletín). Cuando es así, solo lo hacemos con una decisión de adecuación de la Comisión Europea o con las garantías adecuadas del artículo 46 del RGPD.</p>
<p>El servicio de notificaciones de su navegador y el servicio de mapas también pueden tratar datos fuera del Espacio Económico Europeo. No los contrata la asociación y se rigen por sus propias políticas de privacidad.</p>
<p>{{estadisticas_transferencias}}</p>
<p>Lo mismo ocurre con los servicios de contenido incrustado en el foro y, si la asociación los usa, con las plataformas de anuncios, que pueden tratar lo que se anuncia, incluido el nombre público del autor de un artículo.</p>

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
<p>Si tiene una cuenta en este sitio web, puede ejercer algunos de estos derechos directamente desde los "Ajustes de la cuenta" (<em>/perfil</em>): con "Descargar mis datos" obtiene una copia de sus datos (derechos de acceso y portabilidad) y con "Darme de baja" solicita la supresión de su cuenta. Esto cierra su cuenta en la web. No es la baja como socio: para eso, escriba a la asociación. Al darse de baja, su cuenta se desactiva al momento y se anonimiza cuando termina un plazo de gracia ({{plazo_baja}}). Hasta entonces puede cancelar la baja desde el correo que le enviaremos. Al darse de baja se borra la copia de datos que tuviera y se cancelan sus plazas en eventos, mesas y torneos que no han empezado. También sale de las campañas que no han terminado y se retira su solicitud pendiente. Recuperar la cuenta no las devuelve. Lo que debamos conservar puede ser por una obligación legal o por un interés legítimo de la asociación, y en algunos casos puede no tener fecha de fin. Si ya no es socio, su ficha sigue bloqueada hasta que termine el plazo del apartado 7. Si sigue siendo socio, su ficha se mantiene y solo se separa de su cuenta. La copia de sus datos se genera en un archivo que se borra a los 7 días de estar listo.</p>
<p>Asimismo, le informamos de su derecho a presentar una reclamación ante la Agencia Española de Protección de Datos (AEPD), con sede en C/ Jorge Juan, 6, 28001 Madrid, si considera que el tratamiento de sus datos no se ajusta a la normativa vigente. Sitio web: <em>www.aepd.es</em></p>

<h2>11. Protección de menores</h2>
<p>Conforme al artículo 7 de la LOPDGDD, el tratamiento de datos personales de menores de 14 años requerirá el consentimiento de sus padres o tutores legales. La asociación no pide intencionadamente datos de menores de 14 años sin el consentimiento de sus padres o tutores. Si sabe que se ha registrado un menor de 14 años sin ese consentimiento, borrará sus datos. A partir de los 14 años, el propio menor puede dar su consentimiento.</p>

<h2>12. Medidas de seguridad</h2>
<p>Hemos adoptado las medidas técnicas y organizativas apropiadas para garantizar un nivel de seguridad adecuado al riesgo, conforme al artículo 32 del RGPD, incluyendo entre otras:</p>
<ul>
<li>Cifrado de las comunicaciones mediante protocolo SSL/TLS.</li>
<li>Control de acceso a los datos mediante credenciales seguras.</li>
<li>Copias de seguridad periódicas.</li>
<li>Revisiones periódicas de los sistemas de información.</li>
</ul>

<h2>13. Estadísticas de uso</h2>
<p>Si la asociación mide el uso del sitio, usamos una herramienta de estadísticas para saber qué partes de la web se usan. Esto es lo que medimos y cómo:</p>
<ul>
<li>{{estadisticas_herramienta}}</li>
<li><strong>Qué medimos:</strong> la página que visita, sin parámetros ni identificadores (las direcciones que llevan una cifra o un código se cuentan como una sola), la página de la que viene (si es de otro sitio, solo su origen), el tipo de dispositivo, el navegador, el sistema operativo, el tamaño de pantalla y el idioma, que la herramienta recibe de su navegador, y algunas acciones, como apuntarse a una actividad o publicar algo. Nunca su nombre, su correo ni lo que escribe, salvo lo que busca en el buscador del sitio.</li>
<li><strong>Búsquedas y filtros:</strong> lo que busca en el buscador del sitio: ese término se envía en minúsculas y cortado, y solo si no parece un correo, un teléfono, una dirección web ni un código o una clave. Contamos además qué filtros se usan en los listados, solo con los valores que la web ofrece.</li>
<li><strong>Cookies:</strong> la herramienta no usa cookies.</li>
<li><strong>Seudónimo:</strong> para enlazar las páginas que visita en un mismo día usamos un seudónimo que cambia cada día. Lo acompañamos del tipo de público al que pertenece (visitante, persona con cuenta, socio o equipo de la asociación), pero nunca de su nombre, su correo ni ningún otro dato que le identifique.</li>
<li><strong>Dirección IP y navegador:</strong> para unir a su visita las acciones que contamos desde nuestro servidor, pasamos a la herramienta su dirección IP y su navegador. La herramienta los usa para calcular la sesión y su ubicación aproximada (país, región y ciudad), y no guarda la dirección IP.</li>
<li><strong>Reproducciones de la visita:</strong> si la asociación lo ha activado, en algunas páginas públicas se guarda también una reproducción de la visita, con dónde se pulsa y hasta dónde se baja, con los textos y los formularios ocultos según lo que configure la asociación. Se guardan el mismo plazo que el resto de los datos de medición.</li>
<li><strong>Errores del navegador:</strong> si la asociación lo ha activado, contamos los errores de la página, sin su mensaje, y en qué página ocurren.</li>
<li><strong>Panel de gestión:</strong> si la asociación lo ha activado, medimos también el panel de gestión, aparte de la web pública, para saber qué usa el equipo. Esas visitas no se mezclan con las del público.</li>
<li><strong>Lo que no medimos:</strong> las páginas de mensajes privados, de ajustes de la cuenta, de avisos y de recuperación de la contraseña, ni lo que ocurre mientras la administración ve la web como otra cuenta. De esas funciones contamos algunas acciones, como empezar una conversación, abrir un aviso (con su categoría), activar las notificaciones del navegador, guardar el perfil público o cambiar una preferencia, nunca con quién ni su contenido.</li>
<li><strong>No rastrear:</strong> si su navegador pide no ser rastreado (Do Not Track o Global Privacy Control), no medimos nada.</li>
<li><strong>Para qué usamos estos datos:</strong> para saber qué se usa y qué no. No usamos estos datos para saber qué hace una persona concreta.</li>
<li>{{estadisticas_conservacion}}</li>
</ul>
<p>La base legal de esta medición y si es obligatorio darla están en el apartado 5.</p>

<h2>14. Modificaciones de la política de privacidad</h2>
<p>Nos reservamos el derecho de modificar la presente política de privacidad para adaptarla a novedades legislativas o jurisprudenciales. En tales supuestos, se anunciarán en esta página los cambios introducidos. Los plazos de conservación del apartado 7 se actualizan en esta página en el momento en que cambian.</p>
HTML;
    }
}
