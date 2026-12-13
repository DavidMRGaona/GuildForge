<?php

declare(strict_types=1);

return [
    'title' => 'Mensajes',
    'new_title' => 'Nueva conversación',
    'unavailable_title' => 'No disponible mientras impersonas',
    'unavailable_body' => 'Los mensajes privados no se pueden ver mientras impersonas a otra cuenta.',
    'impersonating' => 'Los mensajes privados no están disponibles mientras impersonas.',
    'not_found' => 'No se ha encontrado la conversación.',
    'people' => [
        'erased' => 'Una cuenta eliminada',
        'unnamed' => 'Persona sin nombre público',
    ],
    'refusals' => [
        'off' => 'En este sitio no se pueden abrir conversaciones privadas.',
        'members_only' => 'En este sitio solo los socios pueden abrir conversaciones privadas.',
        'no_public_name' => 'Necesitas un nombre público para escribir mensajes privados.',
        'barred' => 'Ahora mismo no puedes escribir mensajes privados.',
        'cannot_write' => 'No puedes escribir en esta conversación.',
        'alone' => 'No queda nadie más en esta conversación.',
        'unavailable_people' => 'Alguna de las personas elegidas no puede recibir mensajes tuyos.',
        'participants' => 'Una conversación es de 2 a 10 personas, tú incluida.',
        'full' => 'Una conversación admite 10 personas como máximo.',
        'daily_limit' => 'Has abierto 5 conversaciones en las últimas 24 horas. Podrás abrir otra más tarde.',
        'already_in' => 'Alguna de esas personas ya está en la conversación.',
        'not_free' => 'Esta conversación no admite ese cambio.',
        'not_own' => 'Solo puedes borrar tus propios mensajes.',
        'closed' => 'Esta conversación está cerrada.',
        'unavailable' => 'Esta conversación no está disponible ahora.',
        'limit' => 'Esta conversación ha llegado al máximo de mensajes.',
        'nobody_to_read' => 'Ahora mismo nadie puede leer esta conversación.',
    ],
    'invalid' => [
        'blank_body' => 'Escribe un mensaje.',
        'body_too_long' => 'El mensaje no puede pasar de :limit caracteres.',
        'title_too_long' => 'El título no puede pasar de :limit caracteres.',
    ],
    'notices' => [
        'wrote' => ':name te ha escrito',
        'wrote_in' => ':name ha escrito en «:title»',
        'wrote_context' => ':name te ha escrito: :title',
        'answered_context' => ':name ha contestado: :title',
        'added' => ':name te ha añadido a «:title»',
        'added_untitled' => ':name te ha añadido a una conversación',
        'privacy' => 'Por privacidad, el mensaje no va en este correo.',
        'open' => 'Abrir la conversación',
        'subject_type' => 'Conversación',
        'subject_with' => 'Conversación con :names',
        'subject_alone' => 'Conversación sin más participantes',
        'someone' => 'Alguien',
    ],
    'context' => [
        'unavailable' => 'Conversación no disponible',
        'party_unavailable' => 'Participante no disponible',
    ],
];
