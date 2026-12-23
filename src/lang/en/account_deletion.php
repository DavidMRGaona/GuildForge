<?php

declare(strict_types=1);

return [
    'refused' => [
        'impersonating' => 'An account cannot be deleted while you view the site as somebody else.',
        'unknown_account' => 'We could not find your account. Sign in again.',
        'last_administrator' => 'You are the only person with the administrator role. Before deleting your account, give that role to somebody else: in the panel, open People → Users, go into their account, tick the administrator role and save. Without anybody holding it, nobody could look after the site.',
        'grace_period_unavailable' => 'We cannot tell you now when your data would be erased, so we cannot delete your account. Nothing has changed: try again later or write to the administration.',
        'not_inactive' => 'This account was used recently or has not been warned in time yet, so it stays active.',
        'personal_data_unavailable' => 'We cannot check now what would happen to your data, so we cannot delete your account. Nothing has changed: try again later or write to the administration.',
    ],
    'validation' => [
        'confirmation' => 'Tick the box to confirm that you want to delete your account.',
        'code' => 'You have two-factor authentication on. Type a code from your app or a recovery code.',
    ],
    'mail' => [
        'until' => 'If you change your mind, you can keep your account until :when. After that we will erase your data and the account cannot be recovered.',
        'action' => 'Keep my account',
        'member' => 'This closes your account on the site. It does not end your membership of the association: for that, write to the association.',
        'self' => [
            'subject' => 'You asked to delete your account at :site',
            'body' => 'We have deactivated your account at :site, as you asked, and closed all your sessions.',
            'closing' => 'If it was not you, keep your account and change your password as soon as you can: somebody knows it.',
        ],
        'inactive' => [
            'subject' => 'We have deactivated your unused account at :site',
            'body' => 'You have not used your account at :site for a long time, so we have deactivated it.',
            'closing' => 'If you no longer need it, there is nothing for you to do.',
        ],
    ],
    'inactivity' => [
        'subject' => 'Sign in to keep your account at :site',
        'body' => 'You have not used your account at :site for a long time, and we do not keep the data of accounts nobody uses.',
        'until' => 'If you want to keep it, sign in before :when. That is all it takes. Otherwise we will deactivate it and, some days later, erase your data.',
        'action' => 'Sign in',
        'password' => 'If you do not remember your password, you can ask for another one on that same page.',
        'closing' => 'If you no longer need it, there is nothing for you to do.',
    ],
    'notices' => [
        'action' => 'Go to the modules',
        'privacy_action' => 'Go to Privacy',
        'users_action' => 'Go to the users',
        'inactive_accounts' => [
            'subject' => 'Accounts nobody uses: today\'s summary',
            'deactivated' => '{1} An account nobody used was deactivated. Its data will be erased on :date.|[2,*] :count accounts nobody used were deactivated. Their data will be erased on :date.',
            'deactivated_what_to_do' => '{1} Its owner gets a mail to recover it. You can also restore it before that date in People → Users, where it shows as "Being deleted".|[2,*] Each person gets a mail to recover theirs. You can also restore them before that date in People → Users, where they show as "Being deleted".',
            'unmailed' => '{1} The mail to recover it may not reach one of them.|[2,*] The mail to recover them may not reach :count of them.',
            'unmailed_what_to_do' => 'Check the mail settings. If those people write to you, restore their account before that date.',
            'failed' => '{1} An account nobody uses could not be deactivated and stays active.|[2,*] :count accounts nobody uses could not be deactivated and stay active.',
            'failed_what_to_do' => 'It will be tried again tomorrow. The server log has the detail.',
            'failed_sources' => '{1} An account nobody uses could not be deactivated because this fails: :sources. It stays active.|[2,*] :count accounts nobody uses could not be deactivated because this fails: :sources. They stay active.',
            'failed_sources_what_to_do' => 'It will be tried again tomorrow. Check or update the module that fails.',
            'unreachable' => '{1} The warning did not reach an account nobody uses, so it stays active.|[2,*] The warning did not reach :count accounts nobody uses, so they stay active.',
            'unreachable_what_to_do' => 'We will warn again later on. The mail statistics page shows which addresses bounced. If an account is no longer needed, deactivate it and anonymize it in People → Users.',
        ],
        'modules_to_be_left_out' => [
            'subject' => '{1} An account being deleted would leave data in some modules|[2,*] :count accounts being deleted would leave data in some modules',
            'body' => '{1} One account will be erased on :date.|[2,*] :count accounts will be erased, the first one on :date.',
            'inactive' => 'These modules are installed but not running now, and would keep their data: :inactive.',
            'uninstalled' => 'These modules were uninstalled without deleting their data, and would keep it: :uninstalled.',
            'undeclared' => 'These modules do not say what personal data they keep, and might keep some: :undeclared.',
            'inactive_what_to_do' => 'Turn on the ones not running before that date.',
            'uninstalled_what_to_do' => 'Install and enable the uninstalled ones again before that date.',
            'undeclared_what_to_do' => 'Update the ones that do not say what they keep, if there is a version that does, or check them by hand.',
            'once' => 'Once an account is erased, it cannot be done again.',
        ],
        'modules_left_out' => [
            'subject' => '{1} An account was erased, but some modules may still hold data|[2,*] :count accounts were erased, but some modules may still hold data',
            'body' => '{1} The grace period of an account ended and its data was erased, except in some modules.|[2,*] The grace period of :count accounts ended and their data was erased, except in some modules.',
            'inactive' => 'These are not running now and keep theirs: :inactive.',
            'uninstalled' => 'These were uninstalled without deleting their data, and keep it: :uninstalled.',
            'undeclared' => 'These do not say what personal data they keep, and may keep some: :undeclared.',
            'inactive_what_to_do' => 'If you will not use the ones not running again, uninstall them and delete their data.',
            'uninstalled_what_to_do' => 'If you will not use the uninstalled ones again, install them once more and uninstall them deleting their data.',
            'undeclared_what_to_do' => 'Check by hand the ones that do not say what they keep.',
        ],
        'blocked_sources' => [
            'subject' => 'Somebody could not delete their account',
            'body' => 'Somebody tried to delete their account and could not, because what would happen to their data could not be checked. This fails: :sources.',
            'what_to_do' => 'Check or update the module that fails. Until then that person cannot delete their account by themselves, and perhaps nobody can. If it stays the same, we will tell you again tomorrow when somebody tries.',
        ],
        'blocked_period' => [
            'subject' => 'Nobody can delete their account now',
            'body' => 'Somebody tried to delete their account and could not, because the retention periods cannot be read.',
            'what_to_do' => 'Open the "Privacy" page: until the periods can be read, nobody can delete their account by themselves. If it stays the same, we will tell you again tomorrow when somebody tries.',
        ],
        'failed' => [
            'subject' => '{1} An account could not be erased|[2,*] :count accounts could not be erased',
            'body' => '{1} The grace period of an account ended, but its data could not be erased. The account is still deactivated.|[2,*] The grace period of :count accounts ended, but their data could not be erased. The accounts are still deactivated.',
            'what_to_do' => 'It will be tried again tomorrow. The server log has the detail.',
        ],
        'failed_sources' => [
            'subject' => '{1} An account could not be erased|[2,*] :count accounts could not be erased',
            'body' => '{1} The grace period of an account ended, but its data could not be erased because this fails: :sources. The account is still deactivated.|[2,*] The grace period of :count accounts ended, but their data could not be erased because this fails: :sources. The accounts are still deactivated.',
            'what_to_do' => 'It will be tried again tomorrow. Check or update the module that fails.',
        ],
    ],
];
