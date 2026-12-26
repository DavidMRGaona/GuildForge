<?php

declare(strict_types=1);

// What somebody is told of a decision about them (core#1317). Never who decided it, who reported it nor what a
// message said.
return [
    'reason' => 'Reason: :reason',
    'review_at' => 'If you disagree, you can ask for it to be reviewed by writing to :email.',
    'review' => 'If you disagree, you can ask the association to review it.',
    'open_messages' => 'Go to my messages',
    'message_hidden' => [
        'title' => 'Moderation has hidden a private message of yours',
        'body_written_at' => 'Moderation has hidden a private message you wrote on :when. The conversation shows that it was hidden, but not what it said.',
        'body' => 'Moderation has hidden a private message of yours. The conversation shows that it was hidden, but not what it said.',
        'open' => 'See the conversation',
    ],
    'messages_withdrawn' => [
        'title' => 'Moderation has withdrawn your private messages until :until',
        'body' => 'Moderation has withdrawn your private messages until :until. Meanwhile you can read your conversations, but not write in them or start new ones. After that you can write again without doing anything.',
    ],
    'messages_given_back' => [
        'title' => 'You can write private messages again',
        'body' => 'Moderation has given your private messages back earlier than planned. You can now write in your conversations and start new ones.',
    ],
    'account_deactivated' => [
        'subject' => 'We have deactivated your account at :site',
        'body' => 'The administration has deactivated your account at :site, so you can no longer sign in.',
    ],
    // Offered in the panel: they fill the reason, which can be changed
    'usual_reasons' => [
        'message' => [
            'disrespect' => 'It is disrespectful to other people.',
            'harassment' => 'It is harassment or a threat.',
            'spam' => 'It is advertising or spam.',
            'personal_data' => 'It contains personal data of somebody else.',
        ],
        'withdrawal' => [
            'disrespect' => 'You have sent messages that are disrespectful to other people.',
            'harassment' => 'You have sent messages with harassment or threats.',
            'spam' => 'You have sent advertising or spam.',
            'personal_data' => 'You have shared personal data of other people.',
        ],
        'account' => [
            'rules' => 'You have broken the rules of the site several times.',
            'harassment' => 'You have harassed or threatened other people.',
            'spam' => 'The account is used to send advertising or spam.',
            'false_identity' => 'The account pretends to be somebody else.',
        ],
    ],
    'fields' => [
        'usual_reason' => 'Usual reason',
        'usual_reason_placeholder' => 'Choose one or write your own',
        'reason' => 'Reason',
        'reason_required' => 'Write the reason. The person it is about will read it.',
    ],
];
