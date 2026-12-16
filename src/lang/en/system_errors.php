<?php

declare(strict_types=1);

return [
    'notices' => [
        'line' => ':class · :module · :file::line',
        'line_with_origin' => ':error (thrown in :file::line)',
        'action' => 'See the errors',
        'new' => [
            'subject' => 'New server error',
            'body' => 'An error never seen before has appeared. The error\'s text never leaves the server: the details are in the log.',
            'site_title' => 'New server error: :class',
        ],
        'returned' => [
            'subject' => 'An error marked as resolved is back',
            'body' => 'An error marked as resolved has happened again and is open once more.',
            'site_title' => 'A resolved error is back: :class',
        ],
        'many' => [
            'subject' => 'Many new server errors',
            'body' => '{1} In the last hour at least :count new error appeared beyond the :limit told one by one.|[2,*] In the last hour at least :count new errors appeared beyond the :limit told one by one. Something may be down.',
            'more' => 'Those appearing during the rest of the hour are not told one by one: see the «Errores» page. All of them show in the next daily summary.',
            'site_title' => '{1} At least :count more new error in the last hour|[2,*] At least :count more new errors in the last hour',
        ],
        'summary' => [
            'subject' => 'Server errors still happening',
            'body' => '{1} :count open error happened since the previous summary without a notice of its own (:times times in all).|[2,*] :count open errors happened since the previous summary without a notice of their own (:times times in all).',
            'line' => '{1} :error: :times time (:total since it appeared)|[2,*] :error: :times times (:total since it appeared)',
            'more' => '{1} And :count more error.|[2,*] And :count more errors.',
            'site_title' => '{1} :count error still happening|[2,*] :count errors still happening',
            'site_body' => '{1} :times time since the previous summary|[2,*] :times times since the previous summary',
        ],
    ],
];
