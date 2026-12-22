<?php

declare(strict_types=1);

return [
    'subject' => 'Ha cambiado ":title"',
    'intro' => 'Ha cambiado la fecha, la hora o el lugar de un evento al que vas.',
    'event' => 'Evento',
    'when' => 'Cuándo',
    'where' => 'Lugar',
    'change' => ':before → :after',
    'no_location' => 'Sin indicar',
    'open' => 'Ver el evento',
    'subject_type' => 'Evento',
    'editable' => [
        'label' => 'Cambio de fecha, hora o lugar de un evento',
        'description' => 'Aviso a quien va a un evento cuando cambian su fecha, su hora o su lugar. Las líneas con lo que ha cambiado siempre se mantienen.',
        'placeholders' => [
            'event' => 'Título del evento',
            'event_url' => 'Enlace al evento',
        ],
        'sample_title' => 'Partida de presentación',
        'sample_before' => 'Local de la asociación',
        'sample_after' => 'Sala del centro cívico',
    ],
];
