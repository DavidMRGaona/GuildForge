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
    ],
    'invalid' => [
        'blank_body' => 'Escribe un mensaje.',
        'body_too_long' => 'El mensaje no puede pasar de :limit caracteres.',
        'title_too_long' => 'El título no puede pasar de :limit caracteres.',
    ],
    'settings' => [
        'navigation' => 'Mensajes privados',
        'title' => 'Mensajes privados',
        'open_to' => 'Quién puede abrir conversaciones',
        'open_to_help' => 'Las conversaciones de las actividades (por ejemplo, una solicitud a una campaña) funcionan siempre, sea cual sea este ajuste.',
        'options' => [
            'off' => 'Nadie: solo conversaciones de las actividades',
            'public_names' => 'Cualquier cuenta con nombre público',
            'association_members' => 'Solo socios, y solo entre socios',
        ],
        'saved' => 'Ajustes guardados',
    ],
];
