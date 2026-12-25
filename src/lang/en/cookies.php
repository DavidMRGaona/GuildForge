<?php

declare(strict_types=1);

return [
    'columns' => [
        'name' => 'Name',
        'type' => 'Type',
        'purpose' => 'Purpose',
        'duration' => 'Duration',
    ],
    'category' => [
        'necessary' => 'Necessary',
        'preferences' => 'Preferences',
        'analytics' => 'Analytics',
        'marketing' => 'Advertising',
    ],
    'owner' => [
        'first_party' => 'first party',
        'third_party' => 'third party: :provider',
    ],
    'duration' => [
        'minutes' => '{1} :count minute|[2,*] :count minutes',
        'hours' => '{1} :count hour|[2,*] :count hours',
        'days' => '{1} :count day|[2,*] :count days',
        'one_year' => '1 year',
        'since_last_visit' => ':time from your last visit',
        'browser_closed' => 'Until you close the browser',
        'browser_data_cleared' => 'Until you clear the browser data',
        'tab_closed' => 'Until you close the tab',
        'unknown' => 'Not stated',
    ],
    'core' => [
        'session' => 'Recognises your visit from one page to the next and keeps you signed in.',
        'csrf' => 'Checks that the forms you send come from this site and not from another.',
        'remember' => 'Keeps you signed in between visits. It only exists if you tick "Remember me" when signing in, and it is deleted when you sign out.',
        'two_factor_remember' => 'Remembers that you already passed two-factor authentication in this browser. It only exists if you use it and tick "Remember me" when signing in.',
    ],
    'storage' => [
        'theme' => 'Remembers whether you chose the light mode, the dark one or the one of your device.',
        'mail_preferences_view' => 'Remembers how you prefer to see the list of notices in your account settings.',
        'page_reload' => 'Remembers for a moment where you were when the page has to reload in full.',
        'panel' => 'In the admin panel, remembers how you left the menu and the light or dark mode.',
        'web_push' => 'If you turn on notifications in this browser, avoids checking them on every page.',
        'realtime' => 'Remembers how it last connected to receive news without reloading.',
        'usage_errors' => 'Avoids counting the same page error several times in the usage statistics.',
        'usage_searches' => 'Avoids counting the same search several times in the usage statistics.',
        'dismissed_announcements' => 'Remembers which announcements you closed, so they are not shown to you again.',
        'popup_views' => 'Remembers when you saw and when you closed each pop-up window, so it is not repeated too soon.',
        'shown_popups' => 'Stops a pop-up window from opening twice in the same visit.',
        'popup_page_views' => 'Counts the pages you have seen in this visit, to know when to open a pop-up window.',
        'viewed_announcements' => 'Avoids counting the same announcement several times in the usage statistics.',
        'cookie_choice' => 'Keeps your choice of cookies, so you are not asked on every visit.',
        'visitor_id' => 'A random identifier your choice of cookies is recorded with, to be able to prove that you made it.',
        'banner_shown' => 'Avoids counting the cookie notice several times in the usage statistics.',
        'forum_draft' => 'Keeps the forum message you are writing until you publish it or empty it.',
        'forum_split' => 'Remembers the messages a forum moderator has marked to move to another discussion.',
        'survey_draft' => 'Keeps the answers of the survey you are filling in, in case you reload the page.',
    ],
    'embedded' => [
        'none' => 'This site does not embed videos or posts from other services.',
        'some' => 'This site may show videos and posts from other services, served from :services. That content does not load by itself: you have to click to see it or have accepted its cookies. When it loads, the service receives your IP address and may set its own cookies, which are not in the table because that service decides them.',
    ],
    'change' => [
        'with_link' => 'You can change your choice or withdraw your consent whenever you want, as easily as you gave it. To do so,',
        'link' => 'open the cookie preferences',
        'with_banner' => 'You can change your choice or withdraw your consent whenever you want, from the cookie preferences of this site.',
        'without_banner' => 'This site has no notice to choose cookies, so the ones that are not necessary are never set.',
    ],
    'report' => [
        'from_the_message' => 'If you have an account, you can also report it from the message itself in :places, with the "Report" option. Whoever wrote it is not told who reported it.',
        'forum' => 'the forum',
        'messages' => 'private messages',
    ],
    'unavailable' => [
        'tabla_cookies' => 'The full list of cookies cannot be shown right now. Try again later or ask the association for it.',
        'tabla_almacenamiento' => 'The full list of what is kept in your browser cannot be shown right now. Try again later or ask the association for it.',
        'contenido_incrustado' => 'Some pages may have videos or posts from other services, which may receive your IP address and set their own cookies when they load.',
        'cambiar_cookies' => 'If this site has shown you a notice to choose cookies, you can change your choice from its cookie preferences.',
        'denunciar_contenido' => '',
    ],
];
