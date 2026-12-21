<?php

declare(strict_types=1);

return [
    'sources' => [
        'event' => 'Eventos',
    ],
    'children' => [
        'generic' => '{1} :count actividad|[2,*] :count actividades',
    ],
    'public' => [
        'feed_name' => 'Calendario · :site',
    ],
    'personal' => [
        'feed_name' => 'Mi calendario · :site',
        'sign_in_required' => 'Inicia sesión para ver solo lo tuyo.',
    ],
];
