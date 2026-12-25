<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

/**
 * The parts of the privacy policy that never depend on the modules (core#1285): the rules that apply, who is
 * responsible, the principles, the rights, minors, security and changes. Written once, as the policy of
 * core#1061 reviewed them. Nothing here names a module.
 */
final class PolicyFixedText
{
    /** Sections 1 to 4 */
    public static function opening(): string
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
HTML;
    }

    /** The list of rights of section 10 */
    public static function rights(): string
    {
        return <<<'HTML'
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
HTML;
    }

    /** The last paragraph of section 10 */
    public static function complaint(): string
    {
        return <<<'HTML'
<p>Asimismo, le informamos de su derecho a presentar una reclamación ante la Agencia Española de Protección de Datos (AEPD), con sede en C/ Jorge Juan, 6, 28001 Madrid, si considera que el tratamiento de sus datos no se ajusta a la normativa vigente. Sitio web: <em>www.aepd.es</em></p>
HTML;
    }

    /** Sections 11 and 12 */
    public static function minorsAndSecurity(): string
    {
        return <<<'HTML'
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
HTML;
    }

    /** The last section, with the number it has (13, or 14 when the site measures its use) */
    public static function changes(int $number): string
    {
        return str_replace('{{number}}', (string) $number, <<<'HTML'
<h2>{{number}}. Modificaciones de la política de privacidad</h2>
<p>Nos reservamos el derecho de modificar la presente política de privacidad para adaptarla a novedades legislativas o jurisprudenciales. En tales supuestos, se anunciarán en esta página los cambios introducidos. Los plazos de conservación del apartado 7 se actualizan en esta página en el momento en que cambian.</p>
HTML);
    }
}
