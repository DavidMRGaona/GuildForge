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
                'profile' => 'Dirección, "Sobre mí", banner y visibilidad del perfil',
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
        'email_log' => [
            'label' => 'Correos enviados',
            'record' => 'Correo enviado',
            'categories' => [
                'mails' => 'Dirección, asunto, fecha y estado de los correos que te ha enviado la web',
                'mails_purpose' => 'Saber si los correos llegan y resolver los fallos',
            ],
            'fields' => [
                'sent_at' => 'Fecha',
                'subject' => 'Asunto',
                'status' => 'Estado',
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
            'request_record' => 'Petición de una propuesta',
            'categories' => [
                'proposals' => 'Eventos y artículos que has propuesto, tus notas para la revisión y lo que escribiste al pedir algo con ellos',
                'proposals_purpose' => 'Revisar y publicar lo que propones',
            ],
            'fields' => [
                'type' => 'Tipo',
                'title' => 'Título',
                'status' => 'Estado',
                'note' => 'Tu nota',
                'submitted_at' => 'Enviada el',
                'reviewed_at' => 'Revisada el',
                'request' => 'Petición',
                'request_unknown' => 'Petición de una parte de la web que no está activa',
                'request_text' => 'Texto',
                'request_approved' => ':field (al aprobar)',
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
    ],
];
