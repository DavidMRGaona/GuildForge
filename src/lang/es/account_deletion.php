<?php

declare(strict_types=1);

return [
    'refused' => [
        'impersonating' => 'No se puede dar de baja una cuenta mientras ves la web como otra persona.',
        'unknown_account' => 'No hemos encontrado tu cuenta. Vuelve a iniciar sesión.',
        'last_administrator' => 'Eres la única persona con el rol de administración. Antes de darte de baja, dale ese rol a otra persona: en el panel, abre Personas → Usuarios, entra en su cuenta, marca el rol de administración y guarda. Sin nadie con ese rol, el sitio se queda sin quien lo atienda.',
        'grace_period_unavailable' => 'Ahora no podemos decirte cuándo se borrarían tus datos, así que no podemos tramitar la baja. No ha cambiado nada en tu cuenta: inténtalo más tarde o escribe a la administración.',
        'not_inactive' => 'Esta cuenta se ha usado hace poco o todavía no se le ha avisado con tiempo, así que sigue activa.',
        'personal_data_unavailable' => 'Ahora no podemos comprobar qué pasaría con tus datos, así que no podemos tramitar la baja. No ha cambiado nada en tu cuenta: inténtalo más tarde o escribe a la administración.',
    ],
    'validation' => [
        'confirmation' => 'Marca la casilla para confirmar que quieres darte de baja.',
        'code' => 'Tienes activado el doble factor. Escribe un código de tu app o de recuperación.',
    ],
    'mail' => [
        'until' => 'Si cambias de idea, puedes cancelar la baja hasta el :when. Después borraremos tus datos y ya no podrás recuperar la cuenta.',
        'action' => 'Cancelar la baja',
        'member' => 'Esto cierra tu cuenta en la web. No es la baja como socio: para eso, escribe a la asociación.',
        'self' => [
            'subject' => 'Has pedido la baja de tu cuenta en :site',
            'body' => 'Hemos desactivado tu cuenta de :site, como has pedido, y hemos cerrado todas tus sesiones.',
            'closing' => 'Si no has sido tú, cancela la baja y cambia tu contraseña cuanto antes: alguien la conoce.',
        ],
        'inactive' => [
            'subject' => 'Hemos desactivado tu cuenta en :site por falta de uso',
            'body' => 'Hace mucho que no usas tu cuenta de :site, así que la hemos desactivado.',
            'closing' => 'Si ya no la necesitas, no tienes que hacer nada.',
        ],
    ],
    'inactivity' => [
        'subject' => 'Inicia sesión para conservar tu cuenta en :site',
        'body' => 'Hace mucho que no usas tu cuenta de :site, y no guardamos los datos de las cuentas que nadie usa.',
        'until' => 'Si quieres conservarla, inicia sesión antes del :when. Con eso basta. Si no, la desactivaremos y, unos días después, borraremos tus datos.',
        'action' => 'Iniciar sesión',
        'password' => 'Si no recuerdas la contraseña, puedes pedir otra desde esa misma página.',
        'closing' => 'Si ya no la necesitas, no tienes que hacer nada.',
    ],
    'notices' => [
        'action' => 'Ir a los módulos',
        'privacy_action' => 'Ir a Privacidad',
        'users_action' => 'Ir a los usuarios',
        'inactive_accounts' => [
            'subject' => 'Cuentas que nadie usa: resumen de hoy',
            'deactivated' => '{1} Se ha desactivado una cuenta que nadie usaba. Sus datos se borrarán el :date.|[2,*] Se han desactivado :count cuentas que nadie usaba. Sus datos se borrarán el :date.',
            'deactivated_what_to_do' => '{1} La persona recibe un correo para recuperarla. También puedes restaurarla tú antes de esa fecha en Personas → Usuarios, donde sale como "Baja pedida".|[2,*] Cada persona recibe un correo para recuperar la suya. También puedes restaurarlas tú antes de esa fecha en Personas → Usuarios, donde salen como "Baja pedida".',
            'unmailed' => '{1} A una de ellas quizá no le llegue el correo para recuperarla.|[2,*] A :count de ellas quizá no les llegue el correo para recuperarlas.',
            'unmailed_what_to_do' => 'Revisa el envío de correos en los ajustes. Si esas personas te escriben, restaura su cuenta antes de la fecha.',
            'failed' => '{1} Una cuenta que nadie usa no se ha podido desactivar y sigue activa.|[2,*] :count cuentas que nadie usa no se han podido desactivar y siguen activas.',
            'failed_what_to_do' => 'Se volverá a intentar mañana. El detalle está en el registro del servidor.',
            'failed_sources' => '{1} Una cuenta que nadie usa no se ha podido desactivar porque esto falla: :sources. Sigue activa.|[2,*] :count cuentas que nadie usa no se han podido desactivar porque esto falla: :sources. Siguen activas.',
            'failed_sources_what_to_do' => 'Se volverá a intentar mañana. Revisa o actualiza el módulo que falla.',
            'unreachable' => '{1} A una cuenta que nadie usa no le ha llegado el aviso, así que sigue activa.|[2,*] A :count cuentas que nadie usa no les ha llegado el aviso, así que siguen activas.',
            'unreachable_what_to_do' => 'Volveremos a avisar más adelante. En "Estadísticas de correo" puedes ver qué direcciones han rebotado. Si alguna cuenta ya no hace falta, desactívala y anonimízala en Personas → Usuarios.',
        ],
        'modules_to_be_left_out' => [
            'subject' => '{1} Una baja pendiente dejaría datos en algunos módulos|[2,*] :count bajas pendientes dejarían datos en algunos módulos',
            'body' => '{1} Hay una cuenta pendiente de borrar el :date.|[2,*] Hay :count cuentas pendientes de borrar, la primera el :date.',
            'inactive' => 'Estos módulos están instalados, pero no funcionan ahora, y conservarían sus datos: :inactive.',
            'uninstalled' => 'Estos módulos se desinstalaron sin borrar sus datos, y los conservarían: :uninstalled.',
            'undeclared' => 'Estos módulos no declaran qué datos personales guardan y podrían conservar alguno: :undeclared.',
            'inactive_what_to_do' => 'Activa antes de esa fecha los que no funcionan.',
            'uninstalled_what_to_do' => 'Vuelve a instalar y a habilitar antes de esa fecha los desinstalados.',
            'undeclared_what_to_do' => 'Actualiza los que no declaran sus datos, si hay una versión que lo haga, o revísalos a mano.',
            'once' => 'Una vez borrada una cuenta, no se puede repetir.',
        ],
        'modules_left_out' => [
            'subject' => '{1} Se ha borrado una cuenta, pero pueden quedar datos en algunos módulos|[2,*] Se han borrado :count cuentas, pero pueden quedar datos en algunos módulos',
            'body' => '{1} Ha terminado el plazo de una baja y se han borrado sus datos, salvo en algunos módulos.|[2,*] Ha terminado el plazo de :count bajas y se han borrado sus datos, salvo en algunos módulos.',
            'inactive' => 'Estos no funcionan ahora y conservan los suyos: :inactive.',
            'uninstalled' => 'Estos se desinstalaron sin borrar sus datos, y los conservan: :uninstalled.',
            'undeclared' => 'Estos no declaran qué datos personales guardan y pueden conservar alguno: :undeclared.',
            'inactive_what_to_do' => 'Si no vas a volver a usar los que no funcionan, desinstálalos borrando sus datos.',
            'uninstalled_what_to_do' => 'Si no vas a volver a usar los desinstalados, instálalos otra vez y desinstálalos borrando sus datos.',
            'undeclared_what_to_do' => 'Revisa a mano los que no declaran sus datos.',
        ],
        'blocked_sources' => [
            'subject' => 'Alguien no ha podido darse de baja',
            'body' => 'Alguien ha intentado darse de baja y no ha podido, porque no se ha podido comprobar qué pasaría con sus datos. Esto falla: :sources.',
            'what_to_do' => 'Revisa o actualiza el módulo que falla. Mientras siga así, esa persona no podrá darse de baja por su cuenta, y puede que las demás tampoco. Si sigue igual, volveremos a avisarte mañana cuando alguien lo intente.',
        ],
        'blocked_period' => [
            'subject' => 'Ahora nadie puede darse de baja',
            'body' => 'Alguien ha intentado darse de baja y no ha podido, porque no se pueden leer los plazos de conservación.',
            'what_to_do' => 'Abre la página "Privacidad": hasta que los plazos se puedan leer, nadie podrá darse de baja por su cuenta. Si sigue igual, volveremos a avisarte mañana cuando alguien lo intente.',
        ],
        'failed' => [
            'subject' => '{1} No se ha podido completar una baja|[2,*] No se han podido completar :count bajas',
            'body' => '{1} Ha terminado el plazo de una baja, pero no se han podido borrar sus datos. La cuenta sigue desactivada.|[2,*] Ha terminado el plazo de :count bajas, pero no se han podido borrar sus datos. Las cuentas siguen desactivadas.',
            'what_to_do' => 'Se volverá a intentar mañana. El detalle está en el registro del servidor.',
        ],
        'failed_sources' => [
            'subject' => '{1} No se ha podido completar una baja|[2,*] No se han podido completar :count bajas',
            'body' => '{1} Ha terminado el plazo de una baja, pero no se han podido borrar sus datos porque esto falla: :sources. La cuenta sigue desactivada.|[2,*] Ha terminado el plazo de :count bajas, pero no se han podido borrar sus datos porque esto falla: :sources. Las cuentas siguen desactivadas.',
            'what_to_do' => 'Se volverá a intentar mañana. Revisa o actualiza el módulo que falla.',
        ],
    ],
];
