<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

/**
 * The section «Estadísticas de uso» of the privacy policy (core#1306), written once for the template (which
 * says «si la asociación lo ha activado» of what is optional) and for the assembled policy (which says what the
 * site does and leaves out what it does not). What the code does is in `docs/analytics.md`: each sentence
 * is checked against it. The data of the tool (its name, where it is hosted, who serves it, how long the data
 * are kept) are labels read when the text is shown (UsageStatisticsLabels).
 *
 * @internal
 */
final class UsageStatisticsSection
{
    public static function html(int $number, bool $template, bool $heatmaps = true, bool $errors = true, bool $panel = true): string
    {
        $intro = $template
            ? 'Si la asociación mide el uso del sitio, usamos una herramienta de estadísticas para saber qué partes de la web se usan. Esto es lo que medimos y cómo:'
            : 'Para saber qué partes de la web se usan, medimos las visitas y el uso del sitio con una herramienta de estadísticas. Esto es lo que medimos y cómo:';

        $items = [
            '{{estadisticas_herramienta}}',
            '<strong>Qué medimos:</strong> la página que visita, sin parámetros ni identificadores (las direcciones que llevan una cifra o un código se cuentan como una sola), la página de la que viene (si es de otro sitio, solo su origen), el tipo de dispositivo, el navegador, el sistema operativo, el tamaño de pantalla y el idioma, que la herramienta recibe de su navegador, y algunas acciones, como apuntarse a una actividad o publicar algo. Nunca su nombre, su correo ni lo que escribe, salvo lo que busca en el buscador del sitio.',
            '<strong>Búsquedas y filtros:</strong> lo que busca en el buscador del sitio: ese término se envía en minúsculas y cortado, y solo si no parece un correo, un teléfono, una dirección web ni un código o una clave. Contamos además qué filtros se usan en los listados, solo con los valores que la web ofrece.',
            '<strong>Cookies:</strong> la herramienta no usa cookies.',
            '<strong>Seudónimo:</strong> para enlazar las páginas que visita en un mismo día usamos un seudónimo que cambia cada día. Lo acompañamos del tipo de público al que pertenece (visitante, persona con cuenta, socio o equipo de la asociación), pero nunca de su nombre, su correo ni ningún otro dato que le identifique.',
            '<strong>Dirección IP y navegador:</strong> para unir a su visita las acciones que contamos desde nuestro servidor, pasamos a la herramienta su dirección IP y su navegador. La herramienta los usa para calcular la sesión y su ubicación aproximada (país, región y ciudad), y no guarda la dirección IP.',
        ];

        if ($heatmaps) {
            $items[] = '<strong>Reproducciones de la visita:</strong> '.self::optional($template, 'en algunas páginas públicas se guarda también una reproducción de la visita, con dónde se pulsa y hasta dónde se baja, con los textos y los formularios ocultos según lo que configure la asociación. Se guardan el mismo plazo que el resto de los datos de medición.');
        }

        if ($errors) {
            $items[] = '<strong>Errores del navegador:</strong> '.self::optional($template, 'contamos los errores de la página, sin su mensaje, y en qué página ocurren.');
        }

        if ($panel) {
            $items[] = '<strong>Panel de gestión:</strong> '.self::optional($template, 'medimos también el panel de gestión, aparte de la web pública, para saber qué usa el equipo. Esas visitas no se mezclan con las del público.');
        }
        $items[] = '<strong>Lo que no medimos:</strong> las páginas de mensajes privados, de ajustes de la cuenta, de avisos y de recuperación de la contraseña, ni lo que ocurre mientras la administración ve la web como otra cuenta. De esas funciones solo contamos que se ha empezado una conversación, abierto un aviso (con su categoría), activado las notificaciones del navegador o guardado el perfil público (con cuántas partes cambiaron), nunca con quién ni su contenido.';
        $items[] = '<strong>No rastrear:</strong> si su navegador pide no ser rastreado (Do Not Track o Global Privacy Control), no medimos nada.';
        $items[] = '<strong>Para qué usamos estos datos:</strong> para saber qué se usa y qué no. No usamos estos datos para saber qué hace una persona concreta.';
        $items[] = '{{estadisticas_conservacion}}';

        return '<h2>'.$number.'. Estadísticas de uso</h2>'."\n"
            .'<p>'.$intro."</p>\n<ul>\n"
            .implode('', array_map(static fn (string $item): string => '<li>'.$item."</li>\n", $items))
            .'</ul>'."\n"
            ."<p>La base legal de esta medición y si es obligatorio darla están en el apartado 5.</p>\n";
    }

    private static function optional(bool $template, string $sentence): string
    {
        return $template ? 'si la asociación lo ha activado, '.$sentence : $sentence;
    }
}
