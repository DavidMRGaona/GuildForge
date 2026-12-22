<?php

declare(strict_types=1);

return [
    'subject' => '":title" has changed',
    'intro' => 'The date, time or place of an event you are going to has changed.',
    'event' => 'Event',
    'when' => 'When',
    'where' => 'Place',
    'change' => ':before → :after',
    'no_location' => 'Not given',
    'open' => 'See the event',
    'subject_type' => 'Event',
    'editable' => [
        'label' => 'Change of date, time or place of an event',
        'description' => 'Notice to whoever goes to an event when its date, time or place change. The lines with what changed always stay.',
        'placeholders' => [
            'event' => 'Event title',
            'event_url' => 'Link to the event',
        ],
        'sample_title' => 'Introductory game',
        'sample_before' => 'The association premises',
        'sample_after' => 'Community centre room',
    ],
];
