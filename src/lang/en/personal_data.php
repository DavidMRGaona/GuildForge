<?php

declare(strict_types=1);

return [
    'legal_bases' => [
        'consent' => 'Consent',
        'contract' => 'Carrying out what the person asked for',
        'legal_obligation' => 'Legal obligation',
        'vital_interests' => 'Vital interests',
        'public_interest' => 'Public interest',
        'legitimate_interests' => 'The association\'s legitimate interests',
    ],
    'values' => [
        'yes' => 'Yes',
        'no' => 'No',
        'none' => '—',
    ],
    'sources' => [
        'account' => [
            'label' => 'Account',
            'record' => 'Your account',
            'categories' => [
                'identity' => 'Name, public name, email and picture',
                'identity_purpose' => 'Identifying you on the site and writing to you about your account',
                'roles' => 'Roles on the site',
                'roles_purpose' => 'Deciding what you may do on the site',
            ],
            'fields' => [
                'name' => 'Name',
                'display_name' => 'Public name',
                'email' => 'Email',
                'pending_email' => 'Email waiting for confirmation',
                'email_verified_at' => 'Email confirmed on',
                'avatar' => 'Profile picture',
                'created_at' => 'Joined',
                'deactivated_at' => 'Deactivated on',
                'roles' => 'Roles',
            ],
        ],
        'public_profile' => [
            'label' => 'Public profile',
            'record' => 'Your public profile',
            'handles_record' => 'Addresses of your profile',
            'visibilities' => [
                'public' => 'Anybody',
                'members' => 'People with an account',
                'association' => 'Association members',
                'hidden' => 'Only you',
            ],
            'categories' => [
                'profile' => 'Address, "About me", banner and visibility of the profile',
                'profile_purpose' => 'Showing your profile to whoever you choose',
            ],
            'fields' => [
                'handle' => 'Address',
                'visibility' => 'Visibility',
                'bio' => 'About me',
                'banner' => 'Banner',
                'show_membership' => 'Shows membership',
                'created_at' => 'Created on',
                'retired_at' => 'Stopped being used on',
                'current' => 'In use',
            ],
        ],
        'mail_preferences' => [
            'label' => 'Mail preferences',
            'record' => 'Your mail preferences',
            'pause_record' => 'Mail pause',
            'digest_record' => 'Notices waiting for the daily digest',
            'categories' => [
                'preferences' => 'Which mails you want, pauses and daily digest',
                'preferences_purpose' => 'Sending you only the mails you chose',
            ],
            'fields' => [
                'enabled' => 'On',
                'digest' => 'In the daily digest',
                'until' => 'Until',
                'line' => 'Notice',
                'created_at' => 'Date',
            ],
        ],
        'email_log' => [
            'label' => 'Mails sent',
            'record' => 'Mail sent',
            'categories' => [
                'mails' => 'Address, subject, date and status of the mails the site has sent you',
                'mails_purpose' => 'Knowing whether mails arrive and fixing failures',
            ],
            'fields' => [
                'sent_at' => 'Date',
                'subject' => 'Subject',
                'status' => 'Status',
            ],
        ],
        'mail_subject_mutes' => [
            'label' => 'Muted subjects',
            'record' => 'Muted subject',
            'categories' => [
                'mutes' => 'Subjects you want no mail about',
                'mutes_purpose' => 'Not writing to you about what you muted',
            ],
            'fields' => [
                'label' => 'Subject',
                'type' => 'Type',
                'created_at' => 'Muted on',
            ],
        ],
        'site_notifications' => [
            'label' => 'Notices',
            'record' => 'Notice',
            'preferences_record' => 'Your notice preferences',
            'categories' => [
                'notices' => 'Notices you got on the site and whether you read them',
                'notices_purpose' => 'Telling you about what interests you',
                'preferences' => 'Which notices you want',
                'preferences_purpose' => 'Sending you only the notices you chose',
            ],
            'fields' => [
                'title' => 'Title',
                'body' => 'Text',
                'url' => 'Link',
                'notified_at' => 'Date',
                'read_at' => 'Read on',
                'enabled' => 'On',
            ],
        ],
        'web_push' => [
            'label' => 'Browser notices',
            'record' => 'Subscribed browser',
            'preferences_record' => 'Notices you want in the browser',
            'categories' => [
                'subscriptions' => 'Browsers and devices where you get notices (never their keys)',
                'subscriptions_purpose' => 'Sending notices to your browser',
            ],
            'fields' => [
                'browser' => 'Browser',
                'platform' => 'System',
                'created_at' => 'Subscribed on',
                'last_used_at' => 'Last used',
                'categories' => 'Kinds of notice',
            ],
        ],
        'private_messages' => [
            'label' => 'Private messages',
            'record' => 'Message',
            'categories' => [
                'messages' => 'Private messages you wrote, who may write to you, whom you blocked and your reports',
                'messages_purpose' => 'Delivering them to the people you write to',
            ],
            'fields' => [
                'conversation' => 'Conversation',
                'body' => 'Text',
                'created_at' => 'Written on',
                'untitled' => 'Untitled',
                'who_can_write' => 'Who may write to you',
                'person' => 'Person',
                'blocked_at' => 'Blocked on',
                'reason' => 'Reason',
                'note' => 'Your note',
                'reported_at' => 'Reported on',
            ],
            'preference_record' => 'Who may write to you',
            'block_record' => 'Blocked person',
            'report_record' => 'Message you reported',
            'who_can_write' => [
                'anyone' => 'Anybody',
                'association_members' => 'Association members only',
                'nobody' => 'Nobody',
            ],
        ],
        'proposals' => [
            'label' => 'Proposals',
            'record' => 'Proposal',
            'request_record' => 'Request of a proposal',
            'categories' => [
                'proposals' => 'Events and articles you proposed, your notes for the review and what you wrote when asking for something with them',
                'proposals_purpose' => 'Reviewing and publishing what you propose',
            ],
            'fields' => [
                'type' => 'Type',
                'title' => 'Title',
                'status' => 'Status',
                'note' => 'Your note',
                'submitted_at' => 'Sent on',
                'reviewed_at' => 'Reviewed on',
                'request' => 'Request',
                'request_unknown' => 'Request of a part of the site that is not active',
                'request_text' => 'Text',
                'request_approved' => ':field (when approved)',
            ],
            'statuses' => [
                'draft' => 'Returned',
                'pending_review' => 'Under review',
                'approved' => 'Approved',
                'rejected' => 'Rejected',
            ],
            'types' => [
                'event' => 'Event',
                'article' => 'Article',
            ],
        ],
        'impersonations' => [
            'label' => 'Impersonations of your account',
            'record' => 'Impersonation',
            'categories' => [
                'impersonations' => 'When the administration saw the site as your account',
                'impersonations_purpose' => 'Solving problems and keeping a record of every access',
            ],
            'fields' => [
                'mode' => 'Mode',
                'started_at' => 'Started on',
                'ended_at' => 'Ended on',
                'ended_reason' => 'Why it ended',
                'ip' => 'IP address',
                'user_agent' => 'Browser',
            ],
            'performed_record' => 'Impersonation you did',
            'modes' => [
                'read_only' => 'Only looking',
                'simulate' => 'Run and undo',
            ],
            'reasons' => [
                'stopped' => 'Went back to their account',
                'logout' => 'Signed out',
                'revoked' => 'Revoked',
            ],
        ],
        'two_factor' => [
            'label' => 'Two-factor authentication',
            'record' => 'Two-factor authentication',
            'categories' => [
                'two_factor' => 'Whether you have two-step verification and how many recovery codes you have left',
                'two_factor_purpose' => 'Protecting your account',
            ],
            'fields' => [
                'enabled' => 'On',
                'since' => 'Since',
                'recovery_codes_left' => 'Unused recovery codes',
            ],
        ],
    ],
];
