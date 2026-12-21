<?php

declare(strict_types=1);

return [
    'legal_bases' => [
        'consent' => 'Consentimiento',
        'contract' => 'Ejecución de lo que la persona ha pedido',
        'legal_obligation' => 'Obligación legal',
        'vital_interests' => 'Intereses vitales',
        'public_interest' => 'Interés público',
        'legitimate_interests' => 'Interés legítimo de la asociación',
    ],
    'values' => [
        'yes' => 'Sí',
        'no' => 'No',
        'none' => '—',
    ],
    // The ZIP of «Descargar mis datos» (core#1058)
    'archive' => [
        'title' => 'Tus datos en :site',
        'heading' => 'Tus datos personales',
        'intro' => 'Esto es lo que :site guarda sobre ti, tal como estaba el :when.',
        'files' => 'Esta página es la versión para leer. La carpeta «datos» tiene lo mismo en archivos JSON, un formato que otras aplicaciones pueden abrir por si quieres llevártelo a otro sitio.',
        'keep_safe' => 'Guarda estos archivos en un lugar seguro y no los compartas: contienen información personal.',
        'contents' => 'Contenido',
        'category' => ':what. Para qué: :purpose. Base legal: :basis.',
        'json' => 'Los mismos datos en JSON: :source',
        'nothing' => 'No guardamos nada tuyo aquí.',
        'missing' => 'Lo que falta en esta copia',
        'missing_intro' => 'Estas partes de la web estaban desactivadas al preparar la copia y pueden guardar datos tuyos que no están aquí:',
        'missing_help' => 'Si quieres esos datos, pídeselos a la administración del sitio.',
    ],
    'exports' => [
        'download_name' => 'mis-datos',
        'refused' => [
            'too_soon' => 'Ya has pedido una copia hace menos de 24 horas. Podrás pedir otra a partir del :when.',
            'impersonating' => 'No se puede pedir una copia de los datos mientras ves la cuenta de otra persona.',
            'unavailable' => 'No hemos podido registrar la petición. Inténtalo de nuevo más tarde.',
        ],
        'file_gone' => 'La copia de tus datos ya no está en el servidor. Puedes pedir otra desde aquí.',
        'mail' => [
            'requested' => [
                'subject' => 'Se ha pedido una copia de tus datos en :site',
                'body' => 'Se ha pedido una copia de los datos personales de tu cuenta de :site el :when. La estamos preparando y te escribiremos cuando esté lista. Solo se puede descargar iniciando sesión en tu cuenta.',
            ],
            'ready' => [
                'subject' => 'Ya puedes descargar la copia de tus datos de :site',
                'body' => 'La copia de los datos personales de tu cuenta de :site está lista. Es un archivo ZIP con una página para leer y los mismos datos en formato JSON.',
                'until' => 'Puedes descargarla hasta el :until, iniciando sesión en tu cuenta. Después se borra y tendrás que pedir otra.',
                'missing' => 'No incluye los datos de estas partes de la web, que están desactivadas ahora mismo: :modules. Si los quieres, pídeselos a la administración del sitio.',
                'action' => 'Descargar mis datos',
            ],
            'failed' => [
                'subject' => 'No hemos podido preparar la copia de tus datos de :site',
                'body' => 'Algo ha fallado al preparar la copia de los datos personales de tu cuenta de :site, y no te entregamos una copia incompleta. Puedes volver a pedirla ya desde los ajustes de tu cuenta. Si vuelve a fallar, avisa a la administración del sitio.',
            ],
            'not_you' => 'Si no has sido tú, cambia tu contraseña cuanto antes y avisa a la administración del sitio.',
            'not_asked' => 'Si no la pediste tú, cambia tu contraseña cuanto antes y avisa a la administración del sitio.',
            'action' => 'Ir a los ajustes de la cuenta',
        ],
    ],
    'sources' => [
        'account' => [
            'label' => 'Cuenta',
            'record' => 'Tu cuenta',
            'categories' => [
                'identity' => 'Nombre, nombre público, email y foto',
                'identity_purpose' => 'Identificarte en la web y escribirte sobre tu cuenta',
                'roles' => 'Roles en la web',
                'roles_purpose' => 'Decidir qué puedes hacer en la web',
            ],
            'fields' => [
                'name' => 'Nombre',
                'display_name' => 'Nombre público',
                'email' => 'Email',
                'pending_email' => 'Email pendiente de confirmar',
                'email_verified_at' => 'Email confirmado el',
                'avatar' => 'Foto de perfil',
                'created_at' => 'Alta',
                'deactivated_at' => 'Desactivada el',
                'roles' => 'Roles',
            ],
        ],
        'public_profile' => [
            'label' => 'Perfil público',
            'record' => 'Tu perfil público',
            'handles_record' => 'Direcciones de tu perfil',
            'visibilities' => [
                'public' => 'Cualquiera',
                'members' => 'Personas con cuenta',
                'association' => 'Socios y socias',
                'hidden' => 'Solo tú',
            ],
            'categories' => [
                'profile' => 'Dirección, «Sobre mí», banner y visibilidad del perfil',
                'profile_purpose' => 'Mostrar tu perfil a quien tú elijas',
            ],
            'fields' => [
                'handle' => 'Dirección',
                'visibility' => 'Visibilidad',
                'bio' => 'Sobre mí',
                'banner' => 'Banner',
                'show_membership' => 'Muestra que es socio o socia',
                'created_at' => 'Creado el',
                'retired_at' => 'Dejó de usarse el',
                'current' => 'En uso',
            ],
        ],
        'mail_preferences' => [
            'label' => 'Preferencias de correo',
            'record' => 'Tus preferencias de correo',
            'pause_record' => 'Pausa del correo',
            'digest_record' => 'Avisos pendientes del resumen diario',
            'categories' => [
                'preferences' => 'Qué correos quieres recibir, pausas y resumen diario',
                'preferences_purpose' => 'Mandarte solo los correos que has elegido',
            ],
            'fields' => [
                'enabled' => 'Activado',
                'digest' => 'En el resumen diario',
                'until' => 'Hasta',
                'line' => 'Aviso',
                'created_at' => 'Fecha',
            ],
        ],
        'mail_subject_mutes' => [
            'label' => 'Temas silenciados',
            'record' => 'Tema silenciado',
            'categories' => [
                'mutes' => 'Temas de los que no quieres recibir correos',
                'mutes_purpose' => 'No escribirte sobre lo que has silenciado',
            ],
            'fields' => [
                'label' => 'Tema',
                'type' => 'Tipo',
                'created_at' => 'Silenciado el',
            ],
        ],
        'site_notifications' => [
            'label' => 'Avisos',
            'record' => 'Aviso',
            'preferences_record' => 'Tus preferencias de avisos',
            'categories' => [
                'notices' => 'Avisos que has recibido en la web y si los has leído',
                'notices_purpose' => 'Avisarte de lo que te interesa',
                'preferences' => 'Qué avisos quieres recibir',
                'preferences_purpose' => 'Mandarte solo los avisos que has elegido',
            ],
            'fields' => [
                'title' => 'Título',
                'body' => 'Texto',
                'url' => 'Enlace',
                'notified_at' => 'Fecha',
                'read_at' => 'Leído el',
                'enabled' => 'Activado',
            ],
        ],
        'web_push' => [
            'label' => 'Avisos en el navegador',
            'record' => 'Navegador suscrito',
            'preferences_record' => 'Avisos que quieres en el navegador',
            'categories' => [
                'subscriptions' => 'Navegadores y dispositivos donde recibes avisos (nunca sus claves)',
                'subscriptions_purpose' => 'Mandarte avisos al navegador',
            ],
            'fields' => [
                'browser' => 'Navegador',
                'platform' => 'Sistema',
                'created_at' => 'Suscrito el',
                'last_used_at' => 'Último uso',
                'categories' => 'Tipos de aviso',
            ],
        ],
        'private_messages' => [
            'label' => 'Mensajes privados',
            'record' => 'Mensaje',
            'categories' => [
                'messages' => 'Mensajes privados que has escrito, quién puede escribirte, a quién has bloqueado y tus denuncias',
                'messages_purpose' => 'Hacerlos llegar a las personas a las que escribes',
            ],
            'fields' => [
                'conversation' => 'Conversación',
                'body' => 'Texto',
                'created_at' => 'Escrito el',
                'untitled' => 'Sin título',
                'who_can_write' => 'Quién puede escribirte',
                'person' => 'Persona',
                'blocked_at' => 'Bloqueada el',
                'reason' => 'Motivo',
                'note' => 'Tu nota',
                'reported_at' => 'Denunciado el',
            ],
            'preference_record' => 'Quién puede escribirte',
            'block_record' => 'Persona bloqueada',
            'report_record' => 'Mensaje que denunciaste',
            'who_can_write' => [
                'anyone' => 'Cualquiera',
                'association_members' => 'Solo socios y socias',
                'nobody' => 'Nadie',
            ],
        ],
        'proposals' => [
            'label' => 'Propuestas',
            'record' => 'Propuesta',
            'categories' => [
                'proposals' => 'Eventos y artículos que has propuesto y tus notas para la revisión',
                'proposals_purpose' => 'Revisar y publicar lo que propones',
            ],
            'fields' => [
                'type' => 'Tipo',
                'title' => 'Título',
                'status' => 'Estado',
                'note' => 'Tu nota',
                'submitted_at' => 'Enviada el',
                'reviewed_at' => 'Revisada el',
            ],
            'statuses' => [
                'draft' => 'Devuelta',
                'pending_review' => 'En revisión',
                'approved' => 'Aprobada',
                'rejected' => 'Rechazada',
            ],
            'types' => [
                'event' => 'Evento',
                'article' => 'Artículo',
            ],
        ],
        'impersonations' => [
            'label' => 'Impersonaciones de tu cuenta',
            'record' => 'Impersonación',
            'categories' => [
                'impersonations' => 'Cuándo la administración ha visto la web como tu cuenta',
                'impersonations_purpose' => 'Resolver problemas y dejar constancia de cada acceso',
            ],
            'fields' => [
                'mode' => 'Modo',
                'started_at' => 'Empezó el',
                'ended_at' => 'Terminó el',
                'ended_reason' => 'Motivo del final',
                'ip' => 'Dirección IP',
                'user_agent' => 'Navegador',
            ],
            'performed_record' => 'Impersonación que hiciste',
            'modes' => [
                'read_only' => 'Solo mirar',
                'simulate' => 'Ejecutar y deshacer',
            ],
            'reasons' => [
                'stopped' => 'Volvió a su cuenta',
                'logout' => 'Cerró sesión',
                'revoked' => 'Revocada',
            ],
        ],
        'two_factor' => [
            'label' => 'Doble factor',
            'record' => 'Doble factor',
            'categories' => [
                'two_factor' => 'Si tienes la verificación en dos pasos y cuántos códigos de recuperación te quedan',
                'two_factor_purpose' => 'Proteger tu cuenta',
            ],
            'fields' => [
                'enabled' => 'Activado',
                'since' => 'Desde',
                'recovery_codes_left' => 'Códigos de recuperación sin usar',
            ],
        ],
        'data_exports' => [
            'label' => 'Copias de tus datos',
            'record' => 'Copia de tus datos',
            'categories' => [
                'requests' => 'Cuándo pediste una copia de tus datos',
                'requests_purpose' => 'Entregarte la copia y no preparar más de una al día',
            ],
            'fields' => [
                'requested_at' => 'Pedida',
                'expires_at' => 'Disponible hasta',
            ],
        ],
    ],
];
