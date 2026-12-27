<?php

declare(strict_types=1);

return [
    'privacy_policy' => 'Política de privacidad',
    'legal_notice' => 'Aviso legal',
    'cookie_policy' => 'Política de cookies',
    'terms_and_conditions' => 'Términos y condiciones',
    'last_updated' => 'Última actualización',
    // What stands for the data protection address when the site has neither that one nor a general one
    'contact_fallback' => 'la dirección de contacto de la asociación',
    // Labels of the privacy policy that follow «Privacidad» (core#1061); see RetentionLabel
    // The clauses below are part of the published privacy policy, like PrivacyPolicyTemplate: changing a
    // word changes what every site that follows the template says without anybody saving anything.
    // PrivacyPolicyTemplateVersionTest fails when the template or these clauses change; then raise
    // PrivacyPolicyTemplate::VERSION so sites are offered the new text, and record the new fingerprint.
    'retention' => [
        'years' => '{1} :count año|[2,*] :count años',
        'days' => '{1} :count día|[2,*] :count días',
        'inactivity_on' => 'mientras la cuenta esté activa y hasta :period después de su última actividad. Se avisará a su titular :notice antes de que se cumpla ese plazo y, si no vuelve a iniciar sesión, la cuenta web se dará de baja al cumplirse y se anonimizará al terminar el plazo de gracia de esa baja (:grace). Si el aviso rebota o no consta que saliera, la cuenta no se da de baja por inactividad. Esta baja no se aplica a las personas que en ese momento sean socias ni a las cuentas que tengan algún rol o función en el sitio, además del de usuario. Las cuentas que desactiva la administración se conservan :period desde que se desactivan, o desde la última vez que la administración decide conservarlas, y después se anonimizan. Antes se avisa a la administración',
        'inactivity_off' => 'mientras la cuenta esté activa y hasta que su titular solicite la baja de la cuenta. Las cuentas que desactiva la administración se conservan sin fecha de fin, salvo que la administración las anonimice',
        'guests_on' => 'se anonimizan :period después de que acabe aquello en lo que participaron, o de que se cancele, y lo que enviaron se conserva sin datos que identifiquen a la persona',
        'guests_off' => 'se conservan hasta que se solicite su supresión',
        'former_members_on' => 'durante :period. Al terminar ese plazo, la ficha se anonimiza: quedan el número y el tipo de socio, las fechas de alta y baja, los periodos y las cuotas, sin datos que identifiquen a la persona',
        'former_members_off' => 'la ficha, ya bloqueada, se conserva sin fecha de fin, con los periodos y las cuotas',
        'internal_logs_on' => 'durante :period desde la fecha de cada entrada',
        'internal_logs_off' => 'sin fecha de fin',
        'accounting_records_on' => 'durante :period desde que se aprueban las cuentas del ejercicio. Los de una subvención, además, hasta que esté cerrada y pase ese tiempo desde el fin de su justificación. Los de un préstamo, una fianza o dinero de otras personas, al menos hasta que se devuelva',
        'accounting_records_off' => 'sin fecha de fin',
        // The sentences about the analytics tool (core#1306): each one is left out when its datum is empty
        'statistics' => [
            'months' => '{1} :count mes|[2,*] :count meses',
            'tool_name' => 'La herramienta es :name.',
            'tool_hosted_in' => 'Está alojada en :place.',
            'tool_hosted_in_alone' => 'La herramienta está alojada en :place.',
            'tool_provider' => 'Se sirve a través de :provider.',
            'tool_provider_alone' => 'La herramienta se sirve a través de :provider.',
            'recipient' => 'El proveedor :provider, que sirve la herramienta de estadísticas y recibe lo que se mide.',
            'transfers' => 'El proveedor :provider, que sirve la herramienta de estadísticas, puede tratar datos fuera del Espacio Económico Europeo. Solo lo hacemos con una decisión de adecuación de la Comisión Europea o con las garantías adecuadas del artículo 46 del RGPD.',
            'retention' => 'Los datos de medición se guardan :period.',
        ],
        'unavailable' => [
            'plazo_socios' => 'durante el plazo que la asociación tiene establecido',
            'plazo_baja' => 'el plazo que la asociación tiene establecido',
            'plazo_correos' => 'el plazo que la asociación tiene establecido',
            'plazo_cookies' => 'el plazo que la asociación tiene establecido',
            'plazo_contactos' => 'el plazo que la asociación tiene establecido',
            'plazo_peticiones' => 'el plazo que la asociación tiene establecido',
            'plazo_propuestas' => 'el plazo que la asociación tiene establecido',
            'plazo_registros' => 'durante el plazo que la asociación tiene establecido',
            'plazo_contabilidad' => 'durante el plazo que la asociación tiene establecido',
            'plazo_inactividad' => 'mientras la cuenta esté activa y durante el plazo de inactividad que la asociación tenga establecido',
            'plazo_invitados' => 'durante el plazo que la asociación tenga establecido para ellos',
        ],
    ],
];
