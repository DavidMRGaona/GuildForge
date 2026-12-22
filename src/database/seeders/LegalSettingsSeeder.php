<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use App\Infrastructure\Legal\PrivacyPolicyTemplateService;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use Illuminate\Database\Seeder;

final class LegalSettingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $settings = [
            'legal_entity_name' => 'GuildForge',
            'legal_entity_cif' => 'G00000000',
            'legal_entity_address' => 'Calle Ejemplo, 1, 28001 Madrid',
            'legal_entity_email' => 'contacto@guildforge.es',
            'legal_entity_phone' => '+34 600 000 000',
            'legal_entity_dpo_email' => 'privacidad@guildforge.es',
            'legal_entity_registry' => 'Inscrita en el Registro de Asociaciones con el número 000000',
            'legal_entity_domain' => 'www.guildforge.es',
            'legal_privacy_published' => '1',
            'legal_privacy_content' => PrivacyPolicyTemplate::content(),
            'legal_notice_published' => '1',
            'legal_notice_content' => $this->getNoticeContent(),
            'legal_cookies_published' => '1',
            'legal_cookies_content' => $this->getCookiesContent(),
            'legal_terms_published' => '1',
            'legal_terms_content' => $this->getTermsContent(),
        ];

        // A site's texts are its own: a row that exists is never overwritten, so seeding again on a
        // site that already edited them (or on one that has not changed them yet) cannot replace them
        foreach ($settings as $key => $value) {
            $setting = SettingModel::firstOrCreate(
                ['key' => $key],
                ['value' => $value]
            );

            // The privacy text just written is the template of this version
            if ($key === PrivacyPolicyTemplateService::CONTENT_KEY && $setting->wasRecentlyCreated) {
                SettingModel::firstOrCreate(
                    ['key' => PrivacyPolicyTemplateService::VERSION_KEY],
                    ['value' => (string) PrivacyPolicyTemplate::VERSION]
                );
            }
        }
    }

    private function getNoticeContent(): string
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
<p>El acceso al sitio web atribuye la condición de usuario e implica la aceptación plena y sin reservas de todas y cada una de las disposiciones incluidas en este aviso legal. El usuario se compromete a hacer un uso adecuado del sitio web, de conformidad con la ley, el presente aviso legal, las buenas costumbres y el orden público.</p>
<p>El usuario se obliga a abstenerse de utilizar el sitio web con fines ilícitos o contrarios a lo establecido en este aviso legal, que resulten lesivos de los derechos e intereses de terceros, o que de cualquier forma puedan dañar, inutilizar, sobrecargar o deteriorar el sitio web o impedir la normal utilización por parte de otros usuarios.</p>

<h2>4. Propiedad intelectual e industrial</h2>
<p>Todos los contenidos del sitio web, incluyendo a título enunciativo pero no limitativo, textos, fotografías, gráficos, imágenes, logotipos, iconos, tecnología, software, enlaces y demás contenidos audiovisuales o sonoros, así como su diseño gráfico y códigos fuente, son propiedad intelectual de {{nombre}} o de terceros que han autorizado su uso, sin que puedan entenderse cedidos al usuario ninguno de los derechos de explotación sobre los mismos más allá de lo estrictamente necesario para el correcto uso del sitio web.</p>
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

    private function getCookiesContent(): string
    {
        return <<<'HTML'
<h2>1. ¿Qué son las cookies?</h2>
<p>Las cookies son pequeños archivos de texto que los sitios web que visita envían al navegador y que se almacenan en el dispositivo del usuario (ordenador, teléfono móvil, tableta, etc.). Estos archivos permiten que el sitio web recuerde información sobre su visita, como su idioma preferido y otras opciones, lo que puede facilitar su próxima visita y hacer que el sitio le resulte más útil.</p>

<h2>2. Tipos de cookies</h2>
<p>Según su finalidad, las cookies pueden clasificarse en:</p>
<ul>
<li><strong>Cookies técnicas o necesarias:</strong> son esenciales para el funcionamiento del sitio web y permiten funcionalidades básicas como la navegación entre páginas, el acceso a áreas seguras o el mantenimiento de la sesión del usuario.</li>
<li><strong>Cookies analíticas:</strong> permiten al titular del sitio web el seguimiento y análisis estadístico del comportamiento de los usuarios. La información recogida mediante estas cookies se utiliza para medir la actividad del sitio web y para la elaboración de perfiles de navegación.</li>
<li><strong>Cookies funcionales:</strong> permiten recordar las preferencias del usuario para ofrecer una experiencia más personalizada, como el idioma, la configuración regional o el tipo de navegador.</li>
</ul>
<p>Según su duración:</p>
<ul>
<li><strong>Cookies de sesión:</strong> se eliminan al cerrar el navegador.</li>
<li><strong>Cookies persistentes:</strong> permanecen almacenadas durante un periodo determinado o hasta que el usuario las elimine.</li>
</ul>
<p>Según quién las gestione:</p>
<ul>
<li><strong>Cookies propias:</strong> gestionadas directamente por {{dominio}}.</li>
<li><strong>Cookies de terceros:</strong> gestionadas por un dominio distinto al del sitio web.</li>
</ul>

<h2>3. Cookies utilizadas en este sitio web</h2>
<p>A continuación se detallan las cookies utilizadas en {{dominio}}:</p>
<table>
<thead>
<tr><th>Nombre</th><th>Tipo</th><th>Finalidad</th><th>Duración</th></tr>
</thead>
<tbody>
<tr><td>XSRF-TOKEN</td><td>Técnica (propia)</td><td>Protección contra falsificación de solicitudes (CSRF)</td><td>Sesión</td></tr>
<tr><td>session</td><td>Técnica (propia)</td><td>Identificación de la sesión del usuario</td><td>Sesión</td></tr>
<tr><td>remember_web_*</td><td>Funcional (propia)</td><td>Recordar la sesión del usuario entre visitas</td><td>5 años</td></tr>
</tbody>
</table>

<h2>4. Cookies de terceros</h2>
<p>Este sitio web puede utilizar servicios de terceros que, a su vez, podrán instalar cookies en su dispositivo para prestar sus servicios. En caso de utilizarse herramientas de análisis web o servicios externos, se informará debidamente en esta sección. {{nombre}} no tiene control sobre las cookies establecidas por terceros.</p>

<h2>5. Gestión y desactivación de cookies</h2>
<p>Puede permitir, bloquear o eliminar las cookies instaladas en su dispositivo mediante la configuración de las opciones de su navegador. A continuación le indicamos cómo hacerlo en los principales navegadores:</p>
<ul>
<li><strong>Google Chrome:</strong> Configuración → Privacidad y seguridad → Cookies y otros datos de sitios.</li>
<li><strong>Mozilla Firefox:</strong> Configuración → Privacidad y seguridad → Cookies y datos del sitio.</li>
<li><strong>Safari:</strong> Preferencias → Privacidad → Gestionar datos de sitios web.</li>
<li><strong>Microsoft Edge:</strong> Configuración → Cookies y permisos del sitio → Cookies y datos almacenados.</li>
</ul>

<h2>6. Consecuencias de desactivar las cookies</h2>
<p>Si desactiva las cookies técnicas o necesarias, es posible que algunas funcionalidades del sitio web dejen de estar disponibles o que su experiencia de navegación se vea afectada. Por ejemplo, podría no mantener su sesión iniciada al navegar entre páginas.</p>

<h2>7. Actualización de la política de cookies</h2>
<p>{{nombre}} puede modificar esta política de cookies en función de cambios legislativos, regulatorios o con la finalidad de adaptar dicha política a las instrucciones dictadas por la Agencia Española de Protección de Datos. Cualquier modificación será publicada en esta página.</p>

<h2>8. Más información</h2>
<p>Si tiene dudas o preguntas sobre esta política de cookies, puede ponerse en contacto con nosotros a través del correo electrónico {{email}} o {{email_dpo}}.</p>
HTML;
    }

    private function getTermsContent(): string
    {
        return <<<'HTML'
<h2>1. Información general</h2>
<p>Las presentes condiciones regulan el uso del sitio web {{dominio}}, titularidad de {{nombre}} (en adelante, «la asociación»), con CIF {{cif}} y domicilio social en {{direccion}}.</p>
<p>Datos de contacto: {{email}} | {{telefono}}<br>
Datos registrales: {{registro}}</p>

<h2>2. Aceptación de las condiciones</h2>
<p>El acceso y uso de este sitio web implica la aceptación expresa y sin reservas de todas las condiciones incluidas en el presente documento, así como en el aviso legal, la política de privacidad y la política de cookies. Si no está de acuerdo con alguna de estas condiciones, le rogamos que no utilice este sitio web.</p>

<h2>3. Acceso y uso del sitio web</h2>
<p>El acceso al sitio web es gratuito, salvo en lo relativo al coste de la conexión a internet suministrada por el proveedor de acceso contratado por el usuario. Determinados contenidos o servicios podrán requerir el registro previo del usuario.</p>
<p>La asociación se reserva el derecho de modificar en cualquier momento la presentación, configuración y contenidos del sitio web, así como las condiciones requeridas para su acceso y uso.</p>

<h2>4. Registro de usuarios</h2>
<p>Para acceder a determinadas funcionalidades del sitio web, el usuario deberá registrarse proporcionando información veraz, exacta, actualizada y completa. El usuario será responsable de mantener la confidencialidad de sus credenciales de acceso y de todas las actividades que se realicen bajo su cuenta.</p>
<p>El usuario se compromete a notificar de inmediato cualquier uso no autorizado de su cuenta o cualquier otra brecha de seguridad.</p>
<p>La asociación se reserva el derecho de suspender o cancelar cuentas de usuario que incumplan las presentes condiciones.</p>

<h2>5. Obligaciones del usuario</h2>
<p>El usuario se compromete a:</p>
<ul>
<li>Hacer un uso adecuado y lícito del sitio web, de conformidad con la legislación vigente, la moral, las buenas costumbres y el orden público.</li>
<li>No introducir o difundir contenidos de carácter racista, xenófobo, pornográfico, de apología del terrorismo, que atenten contra los derechos humanos o contra los derechos de los menores de edad.</li>
<li>No introducir virus, programas maliciosos u otros elementos que puedan causar alteraciones en los sistemas informáticos de la asociación o de terceros.</li>
<li>No intentar acceder a áreas restringidas del sitio web sin la debida autorización.</li>
<li>No suplantar la identidad de otros usuarios.</li>
<li>Respetar los derechos de propiedad intelectual e industrial de la asociación y de terceros.</li>
</ul>

<h2>6. Propiedad intelectual</h2>
<p>Todos los contenidos del sitio web (textos, fotografías, gráficos, imágenes, logotipos, tecnología, software y demás contenidos) son propiedad de la asociación o de terceros que han autorizado su uso. Queda prohibida su reproducción, distribución, comunicación pública o transformación sin autorización expresa, salvo para uso personal y privado.</p>

<h2>7. Publicación de contenidos por usuarios</h2>
<p>La asociación podrá publicar fotografías y contenidos audiovisuales de los eventos y actividades en los que participen los usuarios. La publicación de estos contenidos se realizará conforme a la normativa de protección de datos y protección del derecho a la propia imagen.</p>
<p>Los usuarios que publiquen contenidos en el sitio web (comentarios, foros u otros espacios habilitados) serán responsables de los mismos, garantizando que no vulneran la legislación vigente ni los derechos de terceros. La asociación se reserva el derecho de retirar aquellos contenidos que considere inapropiados o contrarios a estas condiciones.</p>

<h2>8. Protección de datos</h2>
<p>El tratamiento de los datos personales de los usuarios se rige por nuestra política de privacidad, disponible en este mismo sitio web. El uso de este sitio web implica el conocimiento y aceptación de dicha política.</p>

<h2>9. Modificación de las condiciones</h2>
<p>La asociación se reserva el derecho de modificar las presentes condiciones de uso en cualquier momento. Las modificaciones serán publicadas en esta página y entrarán en vigor desde su publicación. El uso continuado del sitio web tras la publicación de las modificaciones implicará la aceptación de las nuevas condiciones.</p>

<h2>10. Nulidad parcial</h2>
<p>Si cualquier cláusula de las presentes condiciones fuera declarada nula o inaplicable, dicha cláusula será excluida sin que ello afecte a la validez y aplicabilidad del resto de condiciones.</p>

<h2>11. Legislación aplicable y jurisdicción</h2>
<p>Las presentes condiciones se rigen por la legislación española. Para la resolución de cualquier controversia derivada del uso de este sitio web, {{nombre}} y el usuario se someten a los Juzgados y Tribunales del domicilio del usuario, siempre que este tenga la condición de consumidor. En caso contrario, ambas partes se someten a los Juzgados y Tribunales correspondientes al domicilio de la asociación.</p>
HTML;
    }
}
