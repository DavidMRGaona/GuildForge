<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Templates;

/**
 * The legal notice (aviso legal) the site offers as a starting point (core#1307). The text a site saves is its
 * own: nothing here ever rewrites it. A line whose datum nobody filled in is left out when the page is shown.
 */
final class LegalNoticeTemplate
{
    /**
     * The fingerprint of the words of every version (LegalTemplateCatalog::fingerprint()). A change of words adds one at
     * the end, so sites are told of it. The earlier ones are what sites have stored: they never change.
     */
    public const array VERSIONS = [
        1 => '997f44fccca0d4c76d8f571be580c951350dc6ba9fbf02dd01a49a7fb1a79f39',
        2 => 'b49f07d155c0e92f4772398355f02333e774a3e7b4f47ee655ae306ff76a762c',
    ];

    public static function content(): string
    {
        return <<<'HTML'
<h2>1. Datos identificativos del titular (art. 10 LSSI-CE)</h2>
<p>En cumplimiento del artículo 10 de la Ley 34/2002, de 11 de julio, de servicios de la sociedad de la información y de comercio electrónico (LSSI-CE), se informa a los usuarios de los siguientes datos:</p>
<p><strong>Titular:</strong> {{nombre}}<br>
CIF/NIF: {{cif}}<br>
Domicilio social: {{direccion}}<br>
Correo electrónico: {{email}}<br>
Teléfono: {{telefono}}<br>
Datos registrales: {{registro}}</p>

<h2>2. Objeto del sitio web</h2>
<p>El presente sitio web, accesible desde {{dominio}}, es titularidad de {{nombre}} y tiene como finalidad la difusión de las actividades, eventos y contenidos de la asociación, así como facilitar la comunicación e interacción con sus socios y el público en general.</p>

<h2>3. Condiciones de uso</h2>
<p>Al usar este sitio web, usted acepta este aviso legal. Si no está de acuerdo con él, le rogamos que no lo utilice. El usuario se compromete a hacer un uso adecuado del sitio web, de conformidad con la ley, el presente aviso legal, las buenas costumbres y el orden público.</p>
<p>El usuario se obliga a abstenerse de utilizar el sitio web con fines ilícitos o contrarios a lo establecido en este aviso legal, que resulten lesivos de los derechos e intereses de terceros, o que de cualquier forma puedan dañar, inutilizar, sobrecargar o deteriorar el sitio web o impedir la normal utilización por parte de otros usuarios.</p>

<h2>4. Propiedad intelectual e industrial</h2>
<p>Todos los contenidos del sitio web, incluyendo a título enunciativo pero no limitativo, textos, fotografías, gráficos, imágenes, logotipos, iconos, tecnología, software, enlaces y demás contenidos audiovisuales o sonoros, así como su diseño gráfico y códigos fuente, son propiedad intelectual de {{nombre}} o de terceros que han autorizado su uso, sin que puedan entenderse cedidos al usuario ninguno de los derechos de explotación sobre los mismos más allá de lo estrictamente necesario para el correcto uso del sitio web. Lo que publican las personas que usan el sitio se rige por los términos y condiciones.</p>
<p>Quedan expresamente prohibidas la reproducción, distribución, comunicación pública y transformación de la totalidad o parte de los contenidos de este sitio web, con fines comerciales, en cualquier soporte y por cualquier medio técnico, sin la autorización expresa y por escrito de {{nombre}}.</p>

<h2>5. Enlaces a terceros</h2>
<p>El sitio web puede contener enlaces a páginas de terceros. {{nombre}} no asume ninguna responsabilidad por el contenido, informaciones o servicios que pudieran aparecer en dichos sitios, que tendrán exclusivamente carácter informativo y que en ningún caso implican relación alguna entre {{nombre}} y las personas o entidades titulares de tales contenidos.</p>

<h2>6. Exclusión de responsabilidad</h2>
<p>{{nombre}} no se hace responsable de:</p>
<ul>
<li>Los daños o perjuicios que pudieran derivarse de interferencias, omisiones, interrupciones, virus informáticos, averías o desconexiones en el funcionamiento operativo del sistema electrónico.</li>
<li>Los retrasos o bloqueos en el uso del sistema causados por deficiencias o sobrecargas en las líneas telefónicas, en el sistema de internet o en otros sistemas electrónicos.</li>
<li>La falta de disponibilidad o continuidad del funcionamiento del sitio web y de los servicios.</li>
<li>Los errores o inexactitudes que pudieran presentar los contenidos del sitio web, si bien se realizarán los esfuerzos oportunos para evitarlos y corregirlos en el menor tiempo posible.</li>
</ul>

<h2>7. Protección de datos</h2>
<p>{{nombre}} cumple con la normativa de protección de datos personales, conforme al Reglamento (UE) 2016/679 (RGPD) y la Ley Orgánica 3/2018 (LOPDGDD). Para más información, consulte nuestra política de privacidad.</p>

<h2>8. Legislación aplicable y jurisdicción</h2>
<p>Las presentes condiciones se rigen por la legislación española. Para la resolución de cualquier controversia que pudiera derivarse del acceso o uso de este sitio web, {{nombre}} y el usuario se someten a los Juzgados y Tribunales del domicilio del usuario, siempre que este sea consumidor. En caso contrario, se someten a los Juzgados y Tribunales correspondientes al domicilio de {{nombre}}.</p>
HTML;
    }
}
