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

<h2>3. Delegado de protección de datos</h2>
<p>Puede contactar con el delegado de protección de datos o responsable de privacidad en la siguiente dirección de correo electrónico: {{email_dpo}}</p>

<h2>4. Principios aplicados al tratamiento de datos</h2>
<p>En el tratamiento de sus datos personales, aplicamos los siguientes principios conforme al artículo 5 del RGPD:</p>
<ul>
<li><strong>Licitud, lealtad y transparencia:</strong> siempre requeriremos su consentimiento para el tratamiento de sus datos personales para uno o varios fines específicos, de los que le informaremos previamente.</li>
<li><strong>Minimización de datos:</strong> solo solicitaremos los datos estrictamente necesarios para los fines para los que los requerimos.</li>
<li><strong>Limitación del plazo de conservación:</strong> los datos se mantendrán durante el tiempo estrictamente necesario para los fines del tratamiento.</li>
<li><strong>Integridad y confidencialidad:</strong> sus datos serán tratados de forma que se garantice una seguridad adecuada, incluida la protección contra el tratamiento no autorizado o ilícito y contra su pérdida, destrucción o daño accidental.</li>
<li><strong>Exactitud:</strong> los datos serán exactos y, si fuera necesario, actualizados.</li>
</ul>

<h2>5. Finalidades del tratamiento</h2>
<p>Tratamos sus datos personales para las siguientes finalidades:</p>
<ul>
<li><strong>Gestión de socios y miembros:</strong> administración de altas, bajas y datos de los miembros de la asociación.</li>
<li><strong>Organización de eventos y actividades:</strong> gestión de inscripciones, comunicaciones relacionadas con eventos, torneos y actividades organizadas.</li>
<li><strong>Gestión del sitio web:</strong> administración de cuentas de usuario, publicación de contenidos y mantenimiento del sitio web {{dominio}}.</li>
<li><strong>Comunicaciones:</strong> envío de boletines informativos, notificaciones sobre actividades y novedades de la asociación.</li>
<li><strong>Galería fotográfica:</strong> publicación de fotografías de eventos y actividades para difusión de las actividades de la asociación.</li>
<li><strong>Cumplimiento de obligaciones legales:</strong> atención a las obligaciones legales que correspondan.</li>
</ul>

<h2>6. Base legal del tratamiento</h2>
<p>La base legal para el tratamiento de sus datos es la siguiente:</p>
<ul>
<li><strong>Consentimiento del interesado</strong> (art. 6.1.a RGPD): para el envío de comunicaciones comerciales, publicación de imágenes y tratamientos que requieran consentimiento expreso.</li>
<li><strong>Ejecución de un contrato o relación asociativa</strong> (art. 6.1.b RGPD): para la gestión de la relación como socio o miembro de la asociación.</li>
<li><strong>Interés legítimo</strong> (art. 6.1.f RGPD): para la difusión de las actividades de la asociación y la mejora de nuestros servicios.</li>
<li><strong>Cumplimiento de obligaciones legales</strong> (art. 6.1.c RGPD): cuando el tratamiento sea necesario para cumplir con una obligación legal.</li>
</ul>

<h2>7. Categorías de datos personales</h2>
<p>Las categorías de datos que tratamos son:</p>
<ul>
<li><strong>Datos identificativos:</strong> nombre, apellidos, DNI/NIE, nombre de usuario.</li>
<li><strong>Datos de contacto:</strong> dirección postal, correo electrónico, teléfono.</li>
<li><strong>Datos de imagen:</strong> fotografías tomadas durante eventos y actividades.</li>
<li><strong>Datos de navegación:</strong> dirección IP, tipo de navegador, páginas visitadas (véase nuestra política de cookies).</li>
</ul>

<h2>8. Plazo de conservación</h2>
<p>Los datos personales se conservarán mientras se mantenga la relación asociativa o de usuario, y una vez finalizada, durante los plazos legalmente establecidos. En concreto:</p>
<ul>
<li><strong>Datos de socios:</strong> durante la vigencia de la relación asociativa. Al causar baja, la ficha se bloquea (art. 32 LOPDGDD): se identifica y se reserva, sin que pueda verse ni usarse, y solo se pone a disposición de jueces y tribunales, del Ministerio Fiscal o de las administraciones públicas competentes para exigir posibles responsabilidades derivadas del tratamiento. Plazo de conservación tras la baja: {{plazo_socios}}. Al terminar ese plazo, la ficha se anonimiza y solo se conservan los periodos de pertenencia y las cuotas, sin datos que identifiquen a la persona.</li>
<li><strong>Datos de usuarios web:</strong> {{plazo_inactividad}}.</li>
<li><strong>Datos de personas invitadas</strong> (quienes se inscriben en una actividad sin tener cuenta): {{plazo_invitados}}.</li>
<li>Datos fiscales y contables: 6 años conforme al Código de Comercio.</li>
<li>Imágenes y fotografías: mientras no se solicite su retirada y exista base legal para su publicación.</li>
</ul>

<h2>9. Destinatarios de los datos</h2>
<p>No se cederán datos personales a terceros, salvo obligación legal. No se realizarán cesiones de datos salvo en los siguientes supuestos:</p>
<ul>
<li>Administraciones públicas cuando así lo exija la normativa vigente.</li>
<li>Proveedores de servicios que actúen como encargados del tratamiento, con los que se ha suscrito el correspondiente contrato de encargo de tratamiento conforme al artículo 28 del RGPD.</li>
</ul>

<h2>10. Transferencias internacionales</h2>
<p>No se realizan transferencias internacionales de datos a países fuera del Espacio Económico Europeo. En caso de que fuera necesario en el futuro, se garantizará el cumplimiento de las garantías adecuadas conforme al capítulo V del RGPD.</p>

<h2>11. Derechos del interesado</h2>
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
<p>Si tiene una cuenta en este sitio web, puede ejercer algunos de estos derechos directamente desde los "Ajustes de la cuenta" (<em>/perfil</em>): con "Descargar mis datos" obtiene una copia de los datos que tenemos sobre usted (derechos de acceso y portabilidad) y con "Darme de baja" solicita la supresión de su cuenta. Al darse de baja, su cuenta se desactiva al momento y se anonimiza cuando termina un plazo de gracia ({{plazo_baja}}). Hasta entonces puede cancelar la baja desde el correo que le enviaremos. Los datos que debamos conservar por ley se bloquean y no se anonimizan hasta que termine su plazo legal.</p>
<p>Asimismo, le informamos de su derecho a presentar una reclamación ante la Agencia Española de Protección de Datos (AEPD), con sede en C/ Jorge Juan, 6, 28001 Madrid, si considera que el tratamiento de sus datos no se ajusta a la normativa vigente. Sitio web: <em>www.aepd.es</em></p>

<h2>12. Protección de menores</h2>
<p>Conforme al artículo 7 de la LOPDGDD, el tratamiento de datos personales de menores de 14 años requerirá el consentimiento de sus padres o tutores legales. La asociación no recopilará intencionadamente datos de menores de 14 años sin el consentimiento verificable de sus padres o tutores.</p>

<h2>13. Medidas de seguridad</h2>
<p>Hemos adoptado las medidas técnicas y organizativas apropiadas para garantizar un nivel de seguridad adecuado al riesgo, conforme al artículo 32 del RGPD, incluyendo entre otras:</p>
<ul>
<li>Cifrado de las comunicaciones mediante protocolo SSL/TLS.</li>
<li>Control de acceso a los datos mediante credenciales seguras.</li>
<li>Copias de seguridad periódicas.</li>
<li>Revisiones periódicas de los sistemas de información.</li>
</ul>

<h2>14. Modificaciones de la política de privacidad</h2>
<p>Nos reservamos el derecho de modificar la presente política de privacidad para adaptarla a novedades legislativas o jurisprudenciales. En tales supuestos, se anunciarán en esta página los cambios introducidos. Los plazos de conservación del apartado 8 se actualizan en esta página en el momento en que cambian.</p>
HTML;
    }
}
