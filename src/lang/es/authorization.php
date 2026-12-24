<?php

declare(strict_types=1);

return [
    'inactive_roles' => [
        'person_subject' => 'Tus roles en :site están en pausa',
        'person_body' => 'Has dejado de ser socio, así que estos roles no funcionan por ahora: :roles. Volverán a funcionar en cuanto renueves.',
        'manager_subject' => ':name tiene roles en pausa',
        'manager_body' => ':name ha dejado de ser socio y estos roles no funcionan por ahora: :roles. Si hay que nombrar a otra persona, quítaselos antes desde su ficha.',
        'person_site_title' => 'Tus roles están en pausa',
        'manager_site_title' => ':name tiene roles en pausa',
        'site_roles' => 'Roles: :roles',
        'manager_digest_line' => ':name tiene roles en pausa: :roles',
    ],
    'two_factor_roles' => [
        'subject' => 'Tus roles en :site esperan al doble factor',
        'body' => 'Estos roles exigen el doble factor y no funcionan mientras no lo tengas activo: :roles. Actívalo en Ajustes de la cuenta, pestaña "Seguridad", y volverán a funcionar al momento.',
        'action' => 'Activar el doble factor',
        'site_title' => 'Tu rol exige doble factor',
    ],
    'tabs' => [
        'content' => 'Contenido',
        'users' => 'Usuarios y roles',
        'site' => 'Sitio',
    ],
    'resources' => [
        'events' => 'Eventos',
        'articles' => 'Artículos',
        'galleries' => 'Galerías',
        'users' => 'Usuarios',
        'roles' => 'Roles',
        'hero_slides' => 'Slides del hero',
        'tags' => 'Etiquetas',
        'menu_items' => 'Menú de navegación',
        'settings' => 'Configuración',
        'search' => 'Búsqueda',
        'knowledge' => 'Guías de ayuda',
        'media' => 'Biblioteca de medios',
        'mail' => 'Correo electrónico',
        'updates' => 'Actualizaciones',
        'admin' => 'Administración',
        'modules' => 'Módulos',
        'dashboard' => 'Escritorio',
        'pages' => 'Páginas',
        'footer' => 'Pie de página',
        'profiles' => 'Perfiles públicos',
        'messages' => 'Mensajes privados',
        'bots' => 'Bots',
        'analytics' => 'Analítica',
        'system_errors' => 'Errores del servidor',
        'privacy' => 'Privacidad',
    ],

    'actions' => [
        'view_any' => 'Ver listado',
        'view' => 'Ver detalle',
        'create' => 'Crear',
        'update' => 'Editar',
        'delete' => 'Eliminar',
        'manage' => 'Gestionar',
        'configure' => 'Configurar',
        'view_stats' => 'Ver estadísticas',
        'access' => 'Acceder',
        'maintenance' => 'Modo mantenimiento',
        'apply' => 'Aplicar',
        'assign_roles' => 'Asignar roles',
    ],

    'permissions' => [
        'events' => [
            'view_any' => 'Ver listado de eventos',
            'view' => 'Ver detalle de evento',
            'create' => 'Crear evento',
            'update' => 'Editar evento',
            'delete' => 'Eliminar evento',
            'propose' => 'Proponer eventos desde la web',
            'review' => 'Revisar propuestas de eventos',
            'publish_proposals_directly' => 'Publicar sus propuestas de eventos sin revisión',
        ],
        'articles' => [
            'view_any' => 'Ver listado de artículos',
            'view' => 'Ver detalle de artículo',
            'create' => 'Crear artículo',
            'update' => 'Editar artículo',
            'delete' => 'Eliminar artículo',
            'propose' => 'Proponer artículos desde la web',
            'review' => 'Revisar propuestas de artículos',
            'publish_proposals_directly' => 'Publicar sus propuestas de artículos sin revisión',
        ],
        'galleries' => [
            'view_any' => 'Ver listado de galerías',
            'view' => 'Ver detalle de galería',
            'create' => 'Crear galería',
            'update' => 'Editar galería',
            'delete' => 'Eliminar galería',
        ],
        'users' => [
            'view_any' => 'Ver listado de usuarios',
            'view' => 'Ver detalle de usuario',
            'create' => 'Crear usuario',
            'update' => 'Editar usuario',
            'delete' => 'Eliminar usuario',
            'assign_roles' => 'Asignar roles a usuarios',
            'impersonate' => 'Impersonar a otras personas',
            'reset_two_factor' => 'Restablecer el doble factor de otras cuentas',
        ],
        'roles' => [
            'view_any' => 'Ver listado de roles',
            'view' => 'Ver detalle de rol',
            'create' => 'Crear rol',
            'update' => 'Editar rol',
            'delete' => 'Eliminar rol',
        ],
        'hero_slides' => [
            'view_any' => 'Ver listado de slides',
            'create' => 'Crear slide',
            'update' => 'Editar slide',
            'delete' => 'Eliminar slide',
        ],
        'tags' => [
            'view_any' => 'Ver listado de etiquetas',
            'create' => 'Crear etiqueta',
            'update' => 'Editar etiqueta',
            'delete' => 'Eliminar etiqueta',
        ],
        'menu_items' => [
            'view_any' => 'Ver listado de elementos de menú',
            'view' => 'Ver detalle de elemento de menú',
            'create' => 'Crear elemento de menú',
            'update' => 'Editar y ordenar elementos de menú',
            'delete' => 'Eliminar elemento de menú',
        ],
        'settings' => [
            'manage' => 'Gestionar configuración del sitio',
            'maintenance' => 'Activar o desactivar el modo mantenimiento',
        ],
        'updates' => [
            'apply' => 'Aplicar actualizaciones',
        ],
        'search' => [
            'view_stats' => 'Ver estadísticas de búsqueda',
        ],
        'knowledge' => [
            'manage' => 'Gestionar las guías de ayuda',
        ],
        'media' => [
            'view_any' => 'Ver la biblioteca de medios',
            'delete' => 'Borrar archivos sin usar',
        ],
        'mail' => [
            'configure' => 'Configurar correo electrónico',
            'view_stats' => 'Ver estadísticas de correo',
            'manage_content' => 'Editar el contenido de los correos',
        ],
        'admin' => [
            'access' => 'Acceder al panel de administración',
        ],
        'modules' => [
            'manage' => 'Gestionar módulos',
            'configure' => 'Configurar módulos',
        ],
        'dashboard' => [
            'configure' => 'Configurar el escritorio',
        ],
        'pages' => [
            'manage' => 'Gestionar páginas legales y "Sobre nosotros"',
        ],
        'footer' => [
            'manage' => 'Componer el pie de página',
        ],
        'profiles' => [
            'moderate' => 'Restablecer perfiles públicos',
        ],
        'messages' => [
            'moderate' => 'Moderar mensajes privados denunciados',
        ],
        'bots' => [
            'manage' => 'Gestionar bots',
        ],
        'analytics' => [
            'configure' => 'Configurar la analítica de uso',
        ],
        'privacy' => [
            'manage' => 'Gestionar la privacidad y los datos personales',
        ],
        'system_errors' => [
            'view' => 'Ver los errores del servidor y recibir sus avisos',
        ],
    ],

    'permission_descriptions' => [
        'mail' => [
            'manage_content' => 'Cambiar el asunto, el texto, la despedida y los botones de los correos que se pueden personalizar, y enviarse pruebas.',
        ],
        'privacy' => [
            'manage' => 'Cambiar los plazos de conservación de la política de privacidad, desactivar los que lo permiten, y ver, descargar y borrar los datos de cualquier persona. Solo para la administración.',
        ],
        'system_errors' => [
            'view' => 'Ver la página "Errores" del panel (qué falla, cuántas veces y en qué módulo, nunca el texto del error), marcarlos como resueltos o ignorarlos, y recibir el aviso de cada error nuevo.',
        ],
        'messages' => [
            'moderate' => 'Ver la copia de los mensajes privados denunciados, ocultarlos y retirar los mensajes privados a una cuenta. Nunca da acceso a las conversaciones.',
        ],
        'events' => [
            'propose' => 'Solo cuenta si el acceso a las propuestas de eventos es "Con el permiso".',
            'publish_proposals_directly' => 'Al enviar una propuesta de evento, se publica sin pasar por revisión.',
        ],
        'articles' => [
            'propose' => 'Solo cuenta si el acceso a las propuestas de artículos es "Con el permiso".',
            'publish_proposals_directly' => 'Al enviar una propuesta de artículo, se publica sin pasar por revisión.',
        ],
        'knowledge' => [
            'manage' => 'Escribir las guías propias del sitio, y ocultar o destacar las oficiales.',
        ],
        'settings' => [
            'manage' => 'Incluye elegir el rol de socio y la verificación de correo.',
        ],
        'users' => [
            'assign_roles' => 'Solo puede dar o quitar roles cuyos permisos tenga.',
            'impersonate' => 'Ver el sitio y el panel como otra persona, sin guardar nada. Solo para la administración.',
            'reset_two_factor' => 'Quitar el doble factor de una cuenta que ha perdido el móvil y los códigos de recuperación. Solo para la administración.',
        ],
        'modules' => [
            'manage' => 'Instalar, habilitar y deshabilitar módulos.',
            'configure' => 'Ajustes de los módulos habilitados. No permite instalarlos ni deshabilitarlos.',
        ],
        'pages' => [
            'manage' => 'Aviso legal, política de privacidad y "Sobre nosotros".',
        ],
        'footer' => [
            'manage' => 'Columnas y bloques del pie de la web, y nombres de los menús del pie.',
        ],
        'profiles' => [
            'moderate' => 'Quitar el "Sobre mí" y el banner del perfil público de una cuenta que se pueda editar. La dirección no cambia.',
        ],
        'bots' => [
            'manage' => 'Ver los bots de los módulos y cambiarles el nombre y el avatar.',
        ],
        'analytics' => [
            'configure' => 'Encender o apagar la medición del uso del sitio con Umami, medir o no el panel y elegir las páginas con mapa de calor.',
        ],
        'admin' => [
            'access' => 'Entrar en el panel de administración.',
        ],
    ],

    'messages' => [
        'sync_started' => 'Sincronizando permisos...',
        'sync_completed' => 'Permisos sincronizados correctamente.',
        'permissions_created' => ':count permiso(s) creado(s).',
        'permissions_updated' => ':count permiso(s) actualizado(s).',
        'roles_created' => ':count rol(es) creado(s).',
        'permissions_assigned' => 'Permisos asignados a roles por defecto.',
        'no_changes' => 'No se realizaron cambios.',
    ],

    'errors' => [
        'cannot_delete_base_role' => 'No se puede eliminar ":role": es el rol base de todas las cuentas.',
        'cannot_restrict_role' => 'El rol ":role" no admite requisito de socio ni máximo de personas.',
        'cannot_require_two_factor' => 'El rol ":role" no puede exigir doble factor.',
        'role_holder_limit' => '[0,1] El rol ":role" ya lo tiene :holders. Quítaselo antes de dárselo a otra persona.|[2,*] El rol ":role" ya lo tienen :holders. Quítaselo a alguien antes de dárselo a otra persona.',
        'admin_only_permissions' => 'El rol ":role" no puede tener estos permisos, que son solo de la administración: :permissions.',
        'role_grant_denied' => 'No puedes dar ni quitar estos roles: :roles.',
    ],

    'member_role' => [
        'assigned' => '{1} :count usuario actualizado|[0,*] :count usuarios actualizados',
        'would_assign' => '{1} :count usuario se actualizaría|[0,*] :count usuarios se actualizarían',
        'missing' => 'No existe el rol "member": créalo (o ejecuta los seeders) antes de lanzar este comando.',
    ],
];
