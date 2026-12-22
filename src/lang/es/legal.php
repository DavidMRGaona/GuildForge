<?php

declare(strict_types=1);

return [
    'privacy_policy' => 'Política de privacidad',
    'legal_notice' => 'Aviso legal',
    'cookie_policy' => 'Política de cookies',
    'terms_and_conditions' => 'Términos y condiciones',
    'last_updated' => 'Última actualización',
    // Labels of the privacy policy that follow «Privacidad» (core#1061); see RetentionLabel
    'retention' => [
        'years' => '{1} :count año|[2,*] :count años',
        'days' => '{1} :count día|[2,*] :count días',
        'inactivity_on' => 'mientras la cuenta esté activa y hasta :period después de su última actividad. Si pasa ese tiempo sin actividad, se avisará a su titular con :notice de antelación y, si no responde, la cuenta se dará de baja. Esta baja automática no se aplica a las personas que en ese momento sean socias ni a las cuentas que tengan algún rol o función en el sitio, además del de usuario',
        'inactivity_off' => 'mientras la cuenta esté activa y hasta que su titular solicite la baja',
        'guests_on' => 'se anonimizan :period después de que acabe la actividad o se cancele la inscripción; la inscripción y las respuestas se conservan sin datos que identifiquen a la persona',
        'guests_off' => 'se conservan hasta que se solicite su supresión',
        'unavailable' => [
            'plazo_socios' => 'el que la asociación tiene establecido',
            'plazo_baja' => 'el que la asociación tiene establecido',
            'plazo_inactividad' => 'mientras la cuenta esté activa y durante el plazo de inactividad que la asociación tenga establecido',
            'plazo_invitados' => 'durante el plazo que la asociación tenga establecido para ellos',
        ],
    ],
];
