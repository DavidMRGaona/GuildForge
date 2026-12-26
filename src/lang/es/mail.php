<?php

declare(strict_types=1);

return [
    'test' => [
        'subject' => ':app: email de prueba',
        'heading' => 'Email de prueba',
        'intro' => 'Este es un correo de prueba enviado desde :app para verificar la configuración del correo electrónico.',
        'driver' => 'Driver',
        'date' => 'Fecha',
        'outro' => 'Si has recibido este correo, la configuración de correo funciona correctamente.',
    ],
    'preferences' => [
        'sections' => [
            'account' => 'Cuenta',
            'site_management' => 'Gestión del sitio',
            'proposals' => 'Propuestas',
            'news' => 'Novedades',
            'events' => 'Eventos',
        ],
        'categories' => [
            'account' => [
                'label' => 'Tu cuenta',
                'description' => 'Verificación del email, cambio de contraseña o de email, bienvenida, avisos sobre tus roles y aviso si hace mucho que no usas la cuenta.',
                'reason' => 'Siempre se envía: confirma algo que has hecho tú, te avisa de un cambio en tu cuenta o te pide una acción.',
            ],
            'account_security' => [
                'label' => 'Seguridad de la cuenta',
                'description' => 'Doble factor activado o desactivado, códigos de recuperación usados o generados de nuevo, copias de tus datos pedidas y baja de la cuenta.',
                'reason' => 'Avisos de seguridad de tu cuenta: si no has sido tú, así te enteras a tiempo.',
            ],
            'decisions' => [
                'label' => 'Decisiones sobre ti',
                'description' => 'Cuando la moderación oculta un mensaje privado tuyo o te retira los mensajes privados, y cuando la administración desactiva tu cuenta, con el motivo.',
                'reason' => 'Siempre se envía: te avisa de una decisión sobre ti o sobre algo que has escrito.',
            ],
            'role_management' => [
                'label' => 'Roles inactivos',
                'description' => 'Aviso cuando una persona a la que puedes conceder roles se queda con alguno inactivo.',
            ],
            'proposals_review' => [
                'label' => 'Propuestas para revisar',
                'description' => 'Aviso cuando alguien envía a revisión un evento o un artículo que puedes revisar.',
            ],
            'proposals_status' => [
                'label' => 'Estado de mis propuestas',
                'description' => 'Aviso cuando se aprueba, se devuelve o se rechaza un evento o un artículo que has propuesto.',
            ],
            'messages' => [
                'label' => 'Mensajes privados',
                'description' => 'Aviso cuando alguien te escribe un mensaje privado o te añade a una conversación. Uno por conversación hasta que la leas, y nunca con el texto del mensaje.',
            ],
            'message_reports' => [
                'label' => 'Mensajes privados denunciados',
                'description' => 'Aviso cuando alguien denuncia un mensaje privado. Por correo, solo la primera denuncia de cada mensaje.',
            ],
            'system_errors' => [
                'label' => 'Errores del servidor',
                'description' => 'Aviso cuando aparece un error nuevo en el servidor o vuelve uno marcado como resuelto, y un resumen al día de los que siguen ocurriendo. Nunca lleva el texto del error.',
            ],
            'account_deletions' => [
                'label' => 'Bajas de cuentas',
                'description' => 'Aviso cuando una baja no se puede pedir o completar, o podría dejar datos en algún módulo, resumen cuando se desactivan cuentas que nadie usa y aviso antes de anonimizar cuentas desactivadas. Si nadie lo recibe, porque está apagado en el correo y en la campana o los correos están en pausa, las cuentas desactivadas no se anonimizan. Nunca dice de quién es la cuenta.',
            ],
            'event_changes' => [
                'label' => 'Cambios en eventos a los que vas',
                'description' => 'Aviso cuando cambian la fecha, la hora o el lugar de un evento en el que estás inscrito o juegas una mesa.',
            ],
            'site_news' => [
                'label' => 'Eventos, artículos y galerías nuevos',
                'description' => 'Aviso en la web cuando se publica un evento, un artículo o una galería nuevos. Solo en la campana, nunca por correo.',
            ],
        ],
    ],
    'footer' => [
        'optional' => '¿No quieres recibir más correos como este?',
        'unsubscribe' => 'Darte de baja de ":category"',
        'choose' => 'Elegir qué correos recibes',
        'mandatory' => 'Este correo siempre se envía. Puedes elegir qué otros recibes :profile.',
        'without_category' => 'Puedes elegir qué correos recibes :profile.',
        'profile_link' => 'en los ajustes de tu cuenta',
        'mute_subject' => 'No recibir más avisos de ":subject"',
        'digest' => 'Recibes este resumen porque elegiste recibir una vez al día los avisos de estas categorías.',
    ],
    'unsubscribe' => [
        'done' => 'Ya no recibirás correos de ":category".',
        'resubscribed' => 'Vuelves a recibir correos de ":category".',
        'mandatory' => 'Los correos de ":category" siempre se envían.',
        'one_click_not_found' => 'Este enlace ya no sirve para darse de baja.',
    ],
    'mute_subject' => [
        'unmuted' => 'Vuelves a recibir avisos de ":subject".',
        'unmuted_untitled' => 'Vuelves a recibir esos avisos.',
    ],
    'digest' => [
        'subject' => '{1} Tu resumen diario: 1 aviso|[2,*] Tu resumen diario: :count avisos',
        'intro' => 'Estos son los avisos que elegiste recibir juntos, una vez al día.',
        'open' => 'Ver',
        'more' => '{1} Y 1 aviso más, el más antiguo, que no cabe en este resumen.|[2,*] Y :count avisos más, los más antiguos, que no caben en este resumen.',
    ],
    // In the mail statistics and in the copy of one's data
    'statuses' => [
        'sent' => 'Enviado',
        'failed' => 'Fallido',
        'bounced' => 'Rebotado',
        'complained' => 'Queja',
    ],
    'failures' => [
        'timed_out' => 'El servicio de correo no ha respondido a tiempo.',
    ],
];
