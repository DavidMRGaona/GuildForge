<?php

declare(strict_types=1);

return [
    'notices' => [
        'line' => ':class · :module · :file::line',
        'line_with_origin' => ':error (lanzado en :file::line)',
        'action' => 'Ver los errores',
        'new' => [
            'subject' => 'Nuevo error en el servidor',
            'body' => 'Ha aparecido un error que no se había visto antes. El texto del error no sale del servidor: el detalle está en el registro.',
            'site_title' => 'Nuevo error en el servidor: :class',
        ],
        'returned' => [
            'subject' => 'Ha vuelto un error marcado como resuelto',
            'body' => 'Un error que se había marcado como resuelto ha vuelto a ocurrir y está otra vez abierto.',
            'site_title' => 'Ha vuelto un error resuelto: :class',
        ],
        'many' => [
            'subject' => 'Muchos errores nuevos en el servidor',
            'body' => '{1} En la última hora ha aparecido al menos :count error nuevo más de los :limit que se avisan uno a uno.|[2,*] En la última hora han aparecido al menos :count errores nuevos más de los :limit que se avisan uno a uno. Puede que algo esté caído.',
            'more' => 'Los que aparezcan durante el resto de la hora no avisarán uno a uno: mira la página "Errores". Todos ellos saldrán en el próximo resumen diario.',
            'site_title' => '{1} Al menos :count error nuevo más en la última hora|[2,*] Al menos :count errores nuevos más en la última hora',
        ],
        'summary' => [
            'subject' => 'Errores del servidor que siguen ocurriendo',
            'body' => '{1} :count error abierto ha ocurrido desde el resumen anterior sin un aviso propio (:times veces en total).|[2,*] :count errores abiertos han ocurrido desde el resumen anterior sin un aviso propio (:times veces en total).',
            'line' => '{1} :error: :times vez (:total desde que apareció)|[2,*] :error: :times veces (:total desde que apareció)',
            'more' => '{1} Y :count error más.|[2,*] Y :count errores más.',
            'site_title' => '{1} :count error sigue ocurriendo|[2,*] :count errores siguen ocurriendo',
            'site_body' => '{1} :times vez desde el resumen anterior|[2,*] :times veces desde el resumen anterior',
        ],
    ],
];
