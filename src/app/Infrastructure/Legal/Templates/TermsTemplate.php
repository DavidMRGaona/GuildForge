<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Templates;

/**
 * The terms and conditions the site offers as a starting point (core#1307). The text a site saves is its own:
 * nothing here ever rewrites it. They never contradict the privacy policy (PolicyWriter), which rules.
 */
final class TermsTemplate
{
    /**
     * The fingerprint of the words of every version (LegalTemplateCatalog::fingerprint()). A change of words adds one at
     * the end, so sites are told of it. The earlier ones are what sites have stored: they never change.
     */
    public const array VERSIONS = [
        1 => '4b84d043ca34beee722c28ba6dbf0af59b71017db2f7b2e0f5a93265f6e85c0f',
        2 => '15f7287d3cfce52bb1b7990afe8b5b067122da5187330935c5d4f722a224a57d',
        3 => '132ac5d052394d1df33973391bd080978b6a192f5b133ec81157b79436219800',
        4 => 'bbb4ae286d8b6504a6d588840ee0fe21c2596608e671de422d33c480dec7a392',
    ];

    public static function content(): string
    {
        return <<<'HTML'
<h2>1. Información general</h2>
<p>Estas condiciones regulan el uso del sitio web {{dominio}}, titularidad de {{nombre}} (en adelante, "la asociación").</p>
<p>CIF/NIF: {{cif}}<br>
Domicilio social: {{direccion}}<br>
Correo electrónico: {{email}}<br>
Teléfono: {{telefono}}<br>
Datos registrales: {{registro}}</p>

<h2>2. Aceptación de las condiciones</h2>
<p>Al usar este sitio web, usted acepta estas condiciones y el aviso legal. Si no está de acuerdo con ellas, le rogamos que no lo utilice.</p>
<p>La política de privacidad y la política de cookies no se aceptan por usar el sitio: le informan de cómo se tratan sus datos y de qué se guarda en su navegador. Cuando algo necesita su consentimiento, se lo pedimos aparte.</p>

<h2>3. Acceso y uso del sitio web</h2>
<p>El acceso al sitio web es gratuito, salvo el coste de su conexión a internet. Algunos contenidos o servicios pueden requerir una cuenta.</p>
<p>La asociación puede cambiar en cualquier momento la presentación, la configuración y los contenidos del sitio web, así como las condiciones para acceder a él y usarlo.</p>

<h2>4. Cuenta de usuario</h2>
<p>Para usar algunas funciones tendrá que crear una cuenta con información veraz y mantenerla actualizada. Usted es responsable de guardar en secreto su contraseña y de lo que se haga con su cuenta. Si cree que alguien la ha usado sin su permiso, avísenos cuanto antes.</p>
<p>Si tiene menos de 14 años, necesita el consentimiento de sus padres o tutores legales para crear una cuenta. A partir de los 14 años puede crearla sin él. Si la asociación sabe que se ha registrado un menor de 14 años sin ese consentimiento, borrará sus datos, como indica la política de privacidad.</p>
<p>Puede darse de baja cuando quiera desde los "Ajustes de la cuenta". La asociación puede suspender o cancelar las cuentas que incumplan estas condiciones.</p>

<h2>5. Obligaciones del usuario</h2>
<p>El usuario se compromete a:</p>
<ul>
<li>Hacer un uso adecuado y lícito del sitio web, de conformidad con la legislación vigente, la moral, las buenas costumbres y el orden público.</li>
<li>No introducir ni difundir contenidos racistas, xenófobos, pornográficos o de apología del terrorismo, ni contenidos que atenten contra los derechos humanos o contra los derechos de los menores de edad.</li>
<li>No acosar, insultar ni amenazar a otras personas, ni publicar sus datos personales sin su permiso.</li>
<li>No introducir virus, programas maliciosos u otros elementos que puedan dañar los sistemas informáticos de la asociación o de terceros.</li>
<li>No intentar acceder a áreas restringidas del sitio web sin la debida autorización.</li>
<li>No hacerse pasar por otra persona.</li>
<li>Respetar los derechos de propiedad intelectual e industrial de la asociación y de terceros.</li>
</ul>

<h2>6. Propiedad intelectual de los contenidos del sitio</h2>
<p>Los contenidos del sitio web (textos, fotografías, gráficos, imágenes, logotipos, tecnología, software y demás contenidos) son de la asociación o de terceros que han autorizado su uso. Queda prohibida su reproducción, distribución, comunicación pública o transformación sin autorización expresa, salvo para uso personal y privado. Lo que publican las personas que usan el sitio se rige por el apartado 7.</p>

<h2>7. Lo que usted publica</h2>
<p>Lo que usted escribe o sube al sitio web sigue siendo suyo. Al publicarlo, autoriza a la asociación, de forma gratuita y no exclusiva, a guardarlo y mostrarlo en este sitio web, y a anunciarlo en sus canales en otras plataformas en los casos que explica la política de privacidad. Esa autorización sirve solo para eso.</p>
<p>Usted responde de lo que publica. Publique solo contenidos propios o que tenga permiso para usar, y que no vulneren la ley ni los derechos de otras personas.</p>
<p>Si se da de baja, al terminar el plazo de gracia su cuenta se anonimiza: se borra su perfil y sus mensajes privados pierden el texto. Lo demás que ya estaba publicado puede seguir en el sitio, sin su nombre, para no dejar huecos en lo que han escrito otras personas. La política de privacidad lo explica con detalle. Si quiere que se retire algo concreto, escriba a {{email}}.</p>

<h2>8. Moderación, avisos y reclamaciones</h2>
<p>La asociación no revisa todo lo que se publica. Algunos contenidos pueden necesitar su aprobación antes de verse. Si un contenido es ilícito o incumple estas condiciones, puede ocultarlo o borrarlo, y puede limitar durante un tiempo que su autor escriba en el sitio o desactivar su cuenta. Lo deciden personas de la asociación, teniendo en cuenta la gravedad, si se repite y los derechos de todas las partes.</p>
<p>Si cree que un contenido es ilícito o incumple estas condiciones, escriba a {{email}}, diga en qué página está y explique por qué. {{denunciar_contenido}}</p>
<p>{{motivo_decisiones}}</p>
<p>Si no está de acuerdo con una decisión sobre algo suyo o sobre un aviso que ha enviado, escriba a {{email}} y pida que se revise. También puede preguntar el motivo de cualquier otra decisión que le afecte. Esto no le impide acudir a los tribunales.</p>

<h2>9. Fotografías de las actividades</h2>
<p>La asociación puede publicar fotografías de sus eventos y actividades. Cuándo le pide su consentimiento y cómo puede pedir que se retire una fotografía se explica en el apartado "Fotografías" de la política de privacidad.</p>

<h2>10. Protección de datos</h2>
<p>La política de privacidad, disponible en este mismo sitio web, explica cómo se tratan sus datos personales y qué derechos tiene.</p>

<h2>11. Modificación de las condiciones</h2>
<p>La asociación puede modificar estas condiciones. Los cambios se publicarán en esta página y se aplicarán desde su publicación. Si no está de acuerdo con ellos, puede dejar de usar el sitio web y dar de baja su cuenta.</p>

<h2>12. Nulidad parcial</h2>
<p>Si alguna cláusula de estas condiciones se declara nula o inaplicable, se tendrá por no puesta y el resto seguirá siendo válido.</p>

<h2>13. Legislación aplicable y jurisdicción</h2>
<p>Estas condiciones se rigen por la legislación española. Para resolver cualquier controversia derivada del uso de este sitio web, {{nombre}} y el usuario se someten a los Juzgados y Tribunales del domicilio del usuario, siempre que este tenga la condición de consumidor. En caso contrario, ambas partes se someten a los Juzgados y Tribunales correspondientes al domicilio de la asociación.</p>
HTML;
    }
}
