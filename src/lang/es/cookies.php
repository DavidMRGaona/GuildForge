<?php

declare(strict_types=1);

// What the cookie policy and the terms say about this site when they are shown (core#1307): published text,
// read by visitors. It addresses them as «usted», like the legal templates.
return [
    'columns' => [
        'name' => 'Nombre',
        'type' => 'Tipo',
        'purpose' => 'Finalidad',
        'duration' => 'Duración',
    ],
    'category' => [
        'necessary' => 'Necesaria',
        'preferences' => 'De preferencias',
        'analytics' => 'De análisis',
        'marketing' => 'De publicidad',
    ],
    'owner' => [
        'first_party' => 'propia',
        'third_party' => 'de terceros: :provider',
    ],
    'duration' => [
        'minutes' => '{1} :count minuto|[2,*] :count minutos',
        'hours' => '{1} :count hora|[2,*] :count horas',
        'days' => '{1} :count día|[2,*] :count días',
        'one_year' => '1 año',
        'since_last_visit' => ':time desde la última visita',
        'browser_closed' => 'Hasta que cierre el navegador',
        'browser_data_cleared' => 'Hasta que borre los datos del navegador',
        'tab_closed' => 'Hasta que cierre la pestaña',
        'unknown' => 'Sin indicar',
    ],
    'core' => [
        'session' => 'Reconoce su visita de una página a otra y mantiene la sesión iniciada.',
        'csrf' => 'Comprueba que los formularios que envía salen de este sitio y no de otro.',
        'remember' => 'Mantiene la sesión iniciada entre visitas. Solo existe si marca "Recordarme" al iniciar sesión, y se borra al cerrarla.',
        'two_factor_remember' => 'Recuerda que ya pasó el doble factor en este navegador. Solo existe si lo usa y marca "Recordarme" al iniciar sesión.',
    ],
    'storage' => [
        'theme' => 'Recuerda si eligió el modo claro, el oscuro o el de su dispositivo.',
        'mail_preferences_view' => 'Recuerda cómo prefiere ver la lista de avisos en los ajustes de la cuenta.',
        'page_reload' => 'Recuerda un momento por dónde iba cuando la página tiene que recargarse entera.',
        'private_history' => 'Cifra en su navegador las páginas de mensajes privados que ha visto, para que no se puedan recuperar con el botón "Atrás" al cerrar la sesión.',
        'panel' => 'En el panel de administración, recuerda cómo dejó el menú y el modo claro u oscuro.',
        'panel_notices' => 'En el panel de administración, guarda un momento los avisos al pasar de una página a otra.',
        'web_push' => 'Si activa las notificaciones en este navegador, evita comprobarlas en cada página.',
        'realtime' => 'Recuerda cómo se conectó la última vez para recibir las novedades sin recargar.',
        'usage_errors' => 'Evita contar varias veces el mismo error de la página en las estadísticas de uso.',
        'usage_searches' => 'Evita contar varias veces la misma búsqueda en las estadísticas de uso.',
        'dismissed_announcements' => 'Recuerda qué anuncios ha cerrado, para no volver a mostrárselos.',
        'popup_views' => 'Recuerda cuándo vio y cuándo cerró cada ventana emergente, para no repetirla antes de tiempo.',
        'shown_popups' => 'Evita que una ventana emergente se abra dos veces en la misma visita.',
        'popup_page_views' => 'Cuenta las páginas que ha visto en esta visita, para saber cuándo abrir una ventana emergente.',
        'viewed_announcements' => 'Evita contar varias veces el mismo anuncio en las estadísticas de uso.',
        'cookie_choice' => 'Guarda su elección sobre las cookies, para no preguntarle en cada visita.',
        'visitor_id' => 'Identificador al azar con el que se registra su elección sobre las cookies, para poder demostrar que la dio.',
        'banner_shown' => 'Evita contar varias veces el aviso de cookies en las estadísticas de uso.',
        'forum_draft' => 'Guarda el mensaje del foro que está escribiendo, hasta que lo publica o lo vacía.',
        'forum_split' => 'Recuerda los mensajes que quien modera el foro ha marcado para separarlos en otro tema.',
        'survey_draft' => 'Guarda las respuestas de la encuesta que está contestando, por si recarga la página.',
    ],
    'embedded' => [
        'map' => 'La página "Nosotros" muestra un mapa de OpenStreetMap, que recibe su dirección IP cuando se carga.',
        'none' => 'Este sitio no incrusta vídeos ni publicaciones de otros servicios.',
        'some' => 'Este sitio puede mostrar vídeos y publicaciones de otros servicios, que se sirven desde :services. Ese contenido no se carga solo: hace falta que usted pulse para verlo o que haya aceptado sus cookies. Al cargarlo, el servicio recibe su dirección IP y puede guardar sus propias cookies, que no salen en la tabla porque las decide ese servicio.',
    ],
    'change' => [
        'with_link' => 'Puede cambiar su elección o retirar su consentimiento cuando quiera, con la misma facilidad con la que lo dio. Para hacerlo,',
        'link' => 'abra las preferencias de cookies',
        'with_banner' => 'Puede cambiar su elección o retirar su consentimiento cuando quiera, desde las preferencias de cookies de este sitio.',
        'without_banner' => 'Este sitio no tiene un aviso para elegir cookies, así que las que no son necesarias no se guardan.',
    ],
    'report' => [
        'from_the_message' => 'Si tiene cuenta, también puede avisar desde el propio mensaje en :places, con la opción "Denunciar". A quien lo escribió no se le dice quién lo ha denunciado.',
        'forum' => 'el foro',
        'messages' => 'los mensajes privados',
    ],
    // Only what the site tells by itself: not every decision (the forum tells nobody of a character it takes away) nor,
    // in a whole discussion, everybody who wrote in it
    'reasons' => [
        'without_forum' => 'Cuando la asociación oculta un mensaje privado suyo o le retira los mensajes privados durante un tiempo, le dice el motivo sin que tenga que pedirlo.',
        'with_forum' => 'Cuando la asociación oculta, borra o no aprueba un tema o un mensaje suyo del foro, le suspende en el foro, oculta un mensaje privado suyo o le retira los mensajes privados durante un tiempo, le dice el motivo sin que tenga que pedirlo. Si oculta o borra un tema entero, el motivo lo recibe quien lo abrió, y a quienes solo escribieron en él se les avisa.',
        // The panel makes whoever deactivates an account choose, and asks to tell whoever broke the rules
        'account' => 'Si desactiva su cuenta por incumplir estas condiciones, también le dice el motivo, por correo.',
    ],
    // When something cannot be read: a sentence that says so, never part of a list
    'unavailable' => [
        'tabla_cookies' => 'La lista de cookies no se puede mostrar completa en este momento. Vuelva a intentarlo más tarde o pídala a la asociación.',
        'tabla_almacenamiento' => 'La lista de lo que se guarda en su navegador no se puede mostrar completa en este momento. Vuelva a intentarlo más tarde o pídala a la asociación.',
        'contenido_incrustado' => 'En algunas páginas puede haber un mapa, vídeos o publicaciones de otros servicios, que pueden recibir su dirección IP y guardar sus propias cookies al cargarse.',
        'cambiar_cookies' => 'Si este sitio le ha mostrado un aviso para elegir cookies, puede cambiar su elección desde sus preferencias de cookies.',
        'denunciar_contenido' => '',
        'motivo_decisiones' => '',
    ],
];
