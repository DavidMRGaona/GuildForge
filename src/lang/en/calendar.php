<?php

declare(strict_types=1);

return [
    'sources' => [
        'event' => 'Events',
    ],
    'children' => [
        'generic' => '{1} :count activity|[2,*] :count activities',
    ],
    'public' => [
        'feed_name' => 'Calendar · :site',
    ],
    'personal' => [
        'feed_name' => 'My calendar · :site',
        'sign_in_required' => 'Sign in to see only your own entries.',
    ],
];
