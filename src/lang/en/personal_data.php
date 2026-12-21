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
    // The ZIP of «Descargar mis datos» (core#1058)
    'archive' => [
        'title' => 'Your data at :site',
        'heading' => 'Your personal data',
        'intro' => 'This is what :site keeps about you, as it was on :when.',
        'files' => 'This page is the version to read. The «datos» folder holds the same in JSON files, a format other applications can open in case you want to take it elsewhere.',
        'keep_safe' => 'Keep these files somewhere safe and do not share them: they hold personal information.',
        'contents' => 'Contents',
        'category' => ':what. What for: :purpose. Legal basis: :basis.',
        'json' => 'The same data in JSON: :source',
        'nothing' => 'We keep nothing of yours here.',
        'missing' => 'What this copy leaves out',
        'missing_intro' => 'These parts of the site were switched off when the copy was prepared and may keep data of yours that is not here:',
        'missing_help' => 'If you want that data, ask the site administration for it.',
    ],
    'exports' => [
        'download_name' => 'my-data',
        'refused' => [
            'too_soon' => 'You asked for a copy less than 24 hours ago. You can ask for another one from :when.',
            'impersonating' => 'A copy of the data cannot be requested while you view somebody else\'s account.',
            'unavailable' => 'We could not register the request. Try again later.',
        ],
        'file_gone' => 'The copy of your data is no longer on the server. You can ask for another one from here.',
        'mail' => [
            'requested' => [
                'subject' => 'A copy of your data was requested at :site',
                'body' => 'A copy of the personal data of your account at :site was requested on :when. We are preparing it and will write to you when it is ready. It can only be downloaded by signing in to your account.',
            ],
            'ready' => [
                'subject' => 'You can now download the copy of your data from :site',
                'body' => 'The copy of the personal data of your account at :site is ready. It is a ZIP file with a page to read and the same data in JSON format.',
                'until' => 'You can download it until :until, signing in to your account. After that it is deleted and you will have to ask for another one.',
                'missing' => 'It does not include the data of these parts of the site, which are switched off right now: :modules. If you want it, ask the site administration for it.',
                'action' => 'Download my data',
            ],
            'failed' => [
                'subject' => 'We could not prepare the copy of your data from :site',
                'body' => 'Something failed while preparing the copy of the personal data of your account at :site, and we do not hand over an incomplete copy. You can ask for it again right away from your account settings. If it fails again, tell the site administration.',
            ],
            'not_you' => 'If it was not you, change your password as soon as possible and tell the site administration.',
            'not_asked' => 'If you did not ask for it, change your password as soon as possible and tell the site administration.',
            'action' => 'Go to the account settings',
        ],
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
                'profile' => 'Address, «About me», banner and visibility of the profile',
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
            'categories' => [
                'proposals' => 'Events and articles you proposed and your notes for the review',
                'proposals_purpose' => 'Reviewing and publishing what you propose',
            ],
            'fields' => [
                'type' => 'Type',
                'title' => 'Title',
                'status' => 'Status',
                'note' => 'Your note',
                'submitted_at' => 'Sent on',
                'reviewed_at' => 'Reviewed on',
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
        'data_exports' => [
            'label' => 'Copies of your data',
            'record' => 'Copy of your data',
            'categories' => [
                'requests' => 'When you asked for a copy of your data',
                'requests_purpose' => 'Handing you the copy and preparing no more than one a day',
            ],
            'fields' => [
                'requested_at' => 'Requested',
                'expires_at' => 'Available until',
            ],
        ],
    ],
];
