<?php

declare(strict_types=1);

return [
    'test' => [
        'subject' => ':app: test email',
        'heading' => 'Test email',
        'intro' => 'This is a test email sent from :app to check the mail configuration.',
        'driver' => 'Driver',
        'date' => 'Date',
        'outro' => 'If you received this email, the mail configuration works.',
    ],
    'preferences' => [
        'sections' => [
            'account' => 'Account',
            'site_management' => 'Site management',
            'proposals' => 'Proposals',
            'news' => 'News',
            'events' => 'Events',
        ],
        'categories' => [
            'account' => [
                'label' => 'Your account',
                'description' => 'Email verification, password or email change, welcome, notices about your roles and a warning if you have not used the account for a long time.',
                'reason' => 'Always sent: it confirms something you did, tells you about a change to your account or asks you to act.',
            ],
            'account_security' => [
                'label' => 'Account security',
                'description' => 'Two-factor authentication turned on or off, recovery codes used or generated again, copies of your data requested, and your account being deleted.',
                'reason' => 'Security notices about your account: if it was not you, this is how you find out in time.',
            ],
            'decisions' => [
                'label' => 'Decisions about you',
                'description' => 'When moderation hides a private message of yours or withdraws your private messages, and when the administration deactivates your account, with the reason.',
                'reason' => 'Always sent: it tells you of a decision about you or about something you wrote.',
            ],
            'role_management' => [
                'label' => 'Inactive roles',
                'description' => 'Notice when someone you can grant roles to is left with an inactive one.',
            ],
            'proposals_review' => [
                'label' => 'Proposals to review',
                'description' => 'Notice when someone sends in an event or an article you can review.',
            ],
            'proposals_status' => [
                'label' => 'Status of my proposals',
                'description' => 'Notice when an event or an article you proposed is approved, returned or rejected.',
            ],
            'messages' => [
                'label' => 'Private messages',
                'description' => 'Notice when somebody writes you a private message or adds you to a conversation. One per conversation until you read it, and never with the text of the message.',
            ],
            'message_reports' => [
                'label' => 'Reported private messages',
                'description' => 'Notice when somebody reports a private message. By mail, only the first report of each message.',
            ],
            'system_errors' => [
                'label' => 'Server errors',
                'description' => 'A notice when a new server error appears or one marked as resolved comes back, and a daily summary of those still happening. Never with the error\'s text.',
            ],
            'account_deletions' => [
                'label' => 'Accounts being deleted',
                'description' => 'Notice when an account deletion cannot be asked for or completed, or might leave data in some module, a summary when accounts nobody uses are deactivated, and a notice before deactivated accounts are anonymized. If nobody gets it, because it is off by mail and in the bell or the mails are paused, deactivated accounts are not anonymized. It never says whose account it is.',
            ],
            'event_changes' => [
                'label' => 'Changes to events you are going to',
                'description' => 'Notice when the date, time or place of an event you registered for or play a table in changes.',
            ],
            'site_news' => [
                'label' => 'New events, articles and galleries',
                'description' => 'Notice on the site when a new event, article or gallery is published. In the bell only, never by mail.',
            ],
        ],
    ],
    'footer' => [
        'optional' => "Don't want to receive more emails like this?",
        'unsubscribe' => 'Unsubscribe from ":category"',
        'choose' => 'Choose which emails you receive',
        'mandatory' => 'This email is always sent. You can choose which others you receive :profile.',
        'without_category' => 'You can choose which emails you receive :profile.',
        'profile_link' => 'in your account settings',
        'mute_subject' => 'Stop notices about ":subject"',
        'digest' => 'You receive this digest because you chose to get the notices of these categories once a day.',
    ],
    'unsubscribe' => [
        'done' => 'You will no longer receive emails of ":category".',
        'resubscribed' => 'You will receive emails of ":category" again.',
        'mandatory' => 'Emails of ":category" are always sent.',
        'one_click_not_found' => 'This link can no longer be used to unsubscribe.',
    ],
    'mute_subject' => [
        'unmuted' => 'You will receive notices about ":subject" again.',
        'unmuted_untitled' => 'You will receive those notices again.',
    ],
    'digest' => [
        'subject' => '{1} Your daily digest: 1 notice|[2,*] Your daily digest: :count notices',
        'intro' => 'These are the notices you chose to receive together, once a day.',
        'open' => 'View',
        'more' => '{1} And 1 more notice, the oldest, that does not fit in this digest.|[2,*] And :count more notices, the oldest, that do not fit in this digest.',
    ],
    // In the mail statistics and in the copy of one's data
    'statuses' => [
        'sent' => 'Sent',
        'failed' => 'Failed',
        'bounced' => 'Bounced',
        'complained' => 'Complaint',
    ],
    'failures' => [
        'timed_out' => 'The mail service did not answer in time.',
    ],
];
