<?php

declare(strict_types=1);

// What somebody is told of a decision about them (core#1317). Never who decided it, who reported it nor what a
// message said.
return [
    'reason' => 'Motivo: :reason',
    'review_at' => 'Si no estás de acuerdo, puedes pedir que se revise escribiendo a :email.',
    'review' => 'Si no estás de acuerdo, puedes pedir a la asociación que se revise.',
    'open_messages' => 'Ir a mis mensajes',
    'message_hidden' => [
        'title' => 'La moderación ha ocultado un mensaje privado tuyo',
        'body_written_at' => 'La moderación ha ocultado un mensaje privado que escribiste el :when. En la conversación se ve que se ha ocultado, pero no lo que decía.',
        'body' => 'La moderación ha ocultado un mensaje privado tuyo. En la conversación se ve que se ha ocultado, pero no lo que decía.',
        'open' => 'Ver la conversación',
    ],
    'messages_withdrawn' => [
        'title' => 'La moderación te ha retirado los mensajes privados hasta el :until',
        'body' => 'La moderación te ha retirado los mensajes privados hasta el :until. Mientras tanto puedes leer tus conversaciones, pero no escribir en ellas ni abrir otras. Después podrás volver a escribir sin hacer nada.',
    ],
    'messages_given_back' => [
        'title' => 'Ya puedes volver a escribir mensajes privados',
        'body' => 'La moderación te ha devuelto los mensajes privados antes de lo previsto. Ya puedes escribir en tus conversaciones y abrir otras.',
    ],
    'account_deactivated' => [
        'subject' => 'Hemos desactivado tu cuenta en :site',
        'body' => 'La administración ha desactivado tu cuenta en :site, así que ya no puedes iniciar sesión.',
    ],
    // Offered in the panel: they fill the reason, which can be changed
    'usual_reasons' => [
        'message' => [
            'disrespect' => 'Falta al respeto a otras personas.',
            'harassment' => 'Es acoso o una amenaza.',
            'spam' => 'Es publicidad o spam.',
            'personal_data' => 'Contiene datos personales de otra persona.',
        ],
        'withdrawal' => [
            'disrespect' => 'Has enviado mensajes que faltan al respeto a otras personas.',
            'harassment' => 'Has enviado mensajes de acoso o amenazas.',
            'spam' => 'Has enviado publicidad o spam.',
            'personal_data' => 'Has compartido datos personales de otras personas.',
        ],
        'account' => [
            'rules' => 'Has incumplido varias veces las normas de convivencia del sitio.',
            'harassment' => 'Has acosado o amenazado a otras personas.',
            'spam' => 'La cuenta se usa para enviar publicidad o spam.',
            'false_identity' => 'La cuenta se hace pasar por otra persona.',
        ],
    ],
    'fields' => [
        'usual_reason' => 'Motivo habitual',
        'usual_reason_placeholder' => 'Elige uno o escribe el tuyo',
        'reason' => 'Motivo',
        'reason_required' => 'Escribe el motivo. Lo leerá la persona afectada.',
    ],
];
