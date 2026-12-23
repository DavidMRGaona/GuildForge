<?php

declare(strict_types=1);

return [
    'formats' => [
        'date' => 'j \d\e F \d\e Y',
        'day_month' => 'j \d\e F',
    ],
    'schedule' => [
        'single_day' => ':date, :time',
        'same_month' => ':start_day–:end_date',
        'same_year' => ':start_day_month – :end_date',
        'different_year' => ':start_date – :end_date',
    ],
    'titles' => [
        'events' => 'Eventos',
        'articles' => 'Artículos',
        'gallery' => 'Galería',
        'calendar' => 'Calendario de eventos',
        'search' => 'Buscar',
        'knowledge' => 'Centro de ayuda',
        'about' => 'Sobre :name',
        'login' => 'Iniciar sesión',
        'two_factor_challenge' => 'Verificación en dos pasos',
        'register' => 'Crear cuenta',
        'choose_public_name' => 'Elige tu nombre público',
        'forgot_password' => 'Recuperar contraseña',
        'reset_password' => 'Restablecer contraseña',
        'verify_email' => 'Verificar correo',
        'profile' => 'Ajustes de la cuenta',
        'notifications' => 'Avisos',
        'public_profile' => 'Perfil de @:handle',
        'mail_unsubscribe' => 'Darte de baja de un tipo de correo',
        'cancel_account_deletion' => 'Cancelar la baja de la cuenta',
        'mail_mute_subject' => 'Dejar de recibir avisos de algo concreto',
        'maintenance' => 'Estamos en mantenimiento',
    ],
    'descriptions' => [
        'articles' => 'Noticias y artículos de la asociación',
        'gallery' => 'Galería de fotos de la asociación',
    ],
];
