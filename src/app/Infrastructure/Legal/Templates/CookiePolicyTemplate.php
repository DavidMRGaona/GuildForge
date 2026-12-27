<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Templates;

/**
 * The cookie policy the site offers as a starting point (core#1307). The text a site saves is its own: nothing
 * here ever rewrites it. What the site keeps in the browser is not written here: the labels of SiteLabel say it
 * when the page is shown, from what the core and the running modules declare.
 */
final class CookiePolicyTemplate
{
    /**
     * The fingerprint of the words of every version (LegalTemplateCatalog::fingerprint()). A change of words adds one at
     * the end, so sites are told of it. The earlier ones are what sites have stored: they never change.
     */
    public const array VERSIONS = [
        1 => '7ace5e1f4244b73597454decc3fa70513fa4582cff87b8366e6634c6935bf9c6',
        2 => '89b2c4ec7f3e4e47eb719091324093fcc61a2f5bc653724d567086b70d2def28',
    ];

    public static function content(): string
    {
        return <<<'HTML'
<h2>1. ¿Qué son las cookies?</h2>
<p>Las cookies son pequeños archivos de texto que un sitio web guarda en su navegador y que puede leer cuando usted vuelve. Sirven, por ejemplo, para mantener la sesión iniciada o recordar lo que ha elegido. Esta página explica también otros datos que {{dominio}} guarda en su navegador sin ser cookies.</p>

<h2>2. Para qué las usa este sitio</h2>
<ul>
<li><strong>Cookies necesarias:</strong> hacen que el sitio funcione. Mantienen la sesión, protegen los formularios y recuerdan lo que usted ha pedido que se recuerde. No necesitan su consentimiento (art. 22.2 de la Ley 34/2002, LSSI-CE).</li>
<li><strong>Las demás:</strong> solo se guardan si usted las acepta. Si no las acepta, puede seguir usando el sitio.</li>
</ul>

<h2>3. Cookies de este sitio</h2>
<p>Estas son las cookies que este sitio puede guardar en su navegador. No todas se guardan siempre: por ejemplo, la de "Recordarme" solo existe si marca esa casilla al iniciar sesión.</p>
<p>{{tabla_cookies}}</p>

<h2>4. Otros datos que se guardan en su navegador</h2>
<p>El sitio usa también el almacenamiento del navegador para recordar algunas cosas en su dispositivo. A diferencia de las cookies, estos datos no se envían solos al sitio en cada visita. Esto es lo que puede guardar:</p>
<p>{{tabla_almacenamiento}}</p>

<h2>5. Contenido de otros servicios</h2>
<p>Las imágenes del sitio las sirve nuestro proveedor de almacenamiento de imágenes, que recibe su dirección IP al mostrarlas.</p>
<p>{{contenido_incrustado}}</p>

<h2>6. Estadísticas de uso</h2>
<p>Las estadísticas propias del sitio, si la asociación las tiene activadas, no usan cookies. La política de privacidad explica qué se mide, para qué y cómo evitarlo. Si el sitio usa además otro servicio de análisis que pone cookies, solo se guardan si usted las acepta, y la asociación las anota en la tabla del apartado 3.</p>

<h2>7. Cómo cambiar su elección o borrar las cookies</h2>
<p>{{cambiar_cookies}}</p>
<p>También puede ver, bloquear o borrar las cookies y los demás datos de este sitio desde los ajustes de privacidad de su navegador. Si bloquea las necesarias, no podrá iniciar sesión ni enviar formularios.</p>

<h2>8. Cambios en esta política</h2>
<p>Las listas de esta página se actualizan solas cuando cambia lo que usa el sitio. {{nombre}} puede cambiar también el resto del texto, y publicará los cambios en esta página.</p>

<h2>9. Más información</h2>
<p>Si tiene dudas sobre esta política de cookies, puede escribir a {{email_dpo}}. Para saber cómo tratamos sus datos personales, consulte la política de privacidad.</p>
HTML;
    }
}
