<?php

declare(strict_types=1);

return [
    'title' => 'Messages',
    'new_title' => 'New conversation',
    'unavailable_title' => 'Not available while impersonating',
    'unavailable_body' => 'Private messages cannot be seen while impersonating another account.',
    'impersonating' => 'Private messages are not available while impersonating.',
    'not_found' => 'Conversation not found.',
    'people' => [
        'erased' => 'A deleted account',
        'unnamed' => 'Person without a public name',
    ],
    'refusals' => [
        'off' => 'Private conversations cannot be opened on this site.',
        'members_only' => 'On this site only members can open private conversations.',
        'no_public_name' => 'You need a public name to write private messages.',
        'barred' => 'You cannot write private messages right now.',
        'cannot_write' => 'You cannot write in this conversation.',
        'alone' => 'Nobody else is left in this conversation.',
        'unavailable_people' => 'Someone you chose cannot receive messages from you.',
        'participants' => 'A conversation has 2 to 10 people, you included.',
        'full' => 'A conversation takes 10 people at most.',
        'daily_limit' => 'You opened 5 conversations in the last 24 hours. You can open another one later.',
        'already_in' => 'Someone you chose is already in the conversation.',
        'not_free' => 'This conversation does not allow that change.',
        'not_own' => 'You can only delete your own messages.',
        'closed' => 'This conversation is closed.',
    ],
    'invalid' => [
        'blank_body' => 'Write a message.',
        'body_too_long' => 'The message cannot be longer than :limit characters.',
        'title_too_long' => 'The title cannot be longer than :limit characters.',
    ],
    'settings' => [
        'navigation' => 'Private messages',
        'title' => 'Private messages',
        'open_to' => 'Who can open conversations',
        'open_to_help' => 'Conversations of activities (for example, a request to join a campaign) always work, whatever this setting.',
        'options' => [
            'off' => 'Nobody: only conversations of activities',
            'public_names' => 'Any account with a public name',
            'association_members' => 'Only members, and only between members',
        ],
        'saved' => 'Settings saved',
    ],
];
