<?php

declare(strict_types=1);

return [
    'inactive_roles' => [
        'person_subject' => 'Your roles on :site are paused',
        'person_body' => 'You are no longer a member of the association, so these roles do not work for now: :roles. They will work again as soon as you renew.',
        'manager_subject' => ':name has paused roles',
        'manager_body' => ':name is no longer a member of the association and these roles do not work for now: :roles. If somebody else has to be appointed, take the roles from them first on their user page.',
        'person_site_title' => 'Your roles are paused',
        'manager_site_title' => ':name has paused roles',
        'site_roles' => 'Roles: :roles',
        'manager_digest_line' => ':name has paused roles: :roles',
    ],
    'two_factor_roles' => [
        'subject' => 'Your roles on :site are waiting for two-factor authentication',
        'body' => 'These roles require two-factor authentication and do not work while it is off: :roles. Turn it on in your account settings, "Security" tab, and they will work again at once.',
        'action' => 'Turn on two-factor authentication',
        'site_title' => 'Your role requires two-factor authentication',
    ],
    'tabs' => [
        'content' => 'Content',
        'users' => 'Users and roles',
        'site' => 'Site',
    ],
    'resources' => [
        'events' => 'Events',
        'articles' => 'Articles',
        'galleries' => 'Galleries',
        'users' => 'Users',
        'roles' => 'Roles',
        'hero_slides' => 'Hero slides',
        'tags' => 'Tags',
        'menu_items' => 'Navigation menu',
        'settings' => 'Settings',
        'search' => 'Search',
        'knowledge' => 'Help guides',
        'media' => 'Media library',
        'mail' => 'Email',
        'updates' => 'Updates',
        'admin' => 'Administration',
        'modules' => 'Modules',
        'dashboard' => 'Dashboard',
        'pages' => 'Pages',
        'footer' => 'Footer',
        'profiles' => 'Public profiles',
        'messages' => 'Private messages',
        'bots' => 'Bots',
        'analytics' => 'Analytics',
        'system_errors' => 'Server errors',
        'privacy' => 'Privacy',
    ],

    'actions' => [
        'view_any' => 'View list',
        'view' => 'View detail',
        'create' => 'Create',
        'update' => 'Edit',
        'delete' => 'Delete',
        'manage' => 'Manage',
        'configure' => 'Configure',
        'view_stats' => 'View statistics',
        'access' => 'Access',
        'maintenance' => 'Maintenance mode',
        'apply' => 'Apply',
        'assign_roles' => 'Assign roles',
    ],

    'permissions' => [
        'events' => [
            'view_any' => 'View events list',
            'view' => 'View event detail',
            'create' => 'Create event',
            'update' => 'Edit event',
            'delete' => 'Delete event',
            'propose' => 'Propose events from the website',
            'review' => 'Review event proposals',
            'publish_proposals_directly' => 'Publish own event proposals without review',
        ],
        'articles' => [
            'view_any' => 'View articles list',
            'view' => 'View article detail',
            'create' => 'Create article',
            'update' => 'Edit article',
            'delete' => 'Delete article',
            'propose' => 'Propose articles from the website',
            'review' => 'Review article proposals',
            'publish_proposals_directly' => 'Publish own article proposals without review',
        ],
        'galleries' => [
            'view_any' => 'View galleries list',
            'view' => 'View gallery detail',
            'create' => 'Create gallery',
            'update' => 'Edit gallery',
            'delete' => 'Delete gallery',
        ],
        'users' => [
            'view_any' => 'View users list',
            'view' => 'View user detail',
            'create' => 'Create user',
            'update' => 'Edit user',
            'delete' => 'Delete user',
            'assign_roles' => 'Assign roles to users',
            'impersonate' => 'Impersonate other people',
            'reset_two_factor' => 'Reset the two-factor authentication of other accounts',
        ],
        'roles' => [
            'view_any' => 'View roles list',
            'view' => 'View role detail',
            'create' => 'Create role',
            'update' => 'Edit role',
            'delete' => 'Delete role',
        ],
        'hero_slides' => [
            'view_any' => 'View slides list',
            'create' => 'Create slide',
            'update' => 'Edit slide',
            'delete' => 'Delete slide',
        ],
        'tags' => [
            'view_any' => 'View tags list',
            'create' => 'Create tag',
            'update' => 'Edit tag',
            'delete' => 'Delete tag',
        ],
        'menu_items' => [
            'view_any' => 'View menu items list',
            'view' => 'View menu item details',
            'create' => 'Create menu item',
            'update' => 'Edit and reorder menu items',
            'delete' => 'Delete menu item',
        ],
        'settings' => [
            'manage' => 'Manage site settings',
            'maintenance' => 'Turn maintenance mode on or off',
        ],
        'updates' => [
            'apply' => 'Apply updates',
        ],
        'search' => [
            'view_stats' => 'View search statistics',
        ],
        'knowledge' => [
            'manage' => 'Manage help guides',
        ],
        'media' => [
            'view_any' => 'View the media library',
            'delete' => 'Delete unused files',
        ],
        'mail' => [
            'configure' => 'Configure email',
            'view_stats' => 'View email statistics',
            'manage_content' => 'Edit mail content',
        ],
        'admin' => [
            'access' => 'Access admin panel',
        ],
        'modules' => [
            'manage' => 'Manage modules',
            'configure' => 'Configure modules',
        ],
        'dashboard' => [
            'configure' => 'Configure the dashboard',
        ],
        'pages' => [
            'manage' => 'Manage legal pages and "About us"',
        ],
        'footer' => [
            'manage' => 'Compose the footer',
        ],
        'profiles' => [
            'moderate' => 'Reset public profiles',
        ],
        'messages' => [
            'moderate' => 'Moderate reported private messages',
        ],
        'bots' => [
            'manage' => 'Manage bots',
        ],
        'analytics' => [
            'configure' => 'Configure usage analytics',
        ],
        'privacy' => [
            'manage' => 'Manage privacy and personal data',
        ],
        'system_errors' => [
            'view' => 'See server errors and get their notices',
        ],
    ],

    'permission_descriptions' => [
        'mail' => [
            'manage_content' => 'Change the subject, text, sign-off and buttons of the mails that can be customized, and send oneself tests.',
        ],
        'privacy' => [
            'manage' => 'Change the retention periods of the privacy policy, switch off the ones that allow it, and see, download and delete the data of any person. Administrators only.',
        ],
        'system_errors' => [
            'view' => 'See the panel\'s "Errors" page (what fails, how often and in which module, never the error\'s text), mark errors as resolved or ignore them, and get the notice of each new error.',
        ],
        'messages' => [
            'moderate' => 'See the copy of reported private messages, hide them and withdraw private messages from an account. It never gives access to the conversations.',
        ],
        'events' => [
            'propose' => 'Only counts when access to event proposals is "With the permission".',
            'publish_proposals_directly' => 'Submitting an event proposal publishes it without review.',
        ],
        'articles' => [
            'propose' => 'Only counts when access to article proposals is "With the permission".',
            'publish_proposals_directly' => 'Submitting an article proposal publishes it without review.',
        ],
        'knowledge' => [
            'manage' => "Write the site's own guides, and hide or star the official ones.",
        ],
        'settings' => [
            'manage' => 'Includes choosing the association member role and email verification.',
        ],
        'users' => [
            'assign_roles' => 'Can only give or remove roles whose permissions they hold.',
            'impersonate' => 'See the site and the panel as another person, without saving anything. Administrators only.',
            'reset_two_factor' => 'Remove the two-factor authentication of an account that lost its phone and recovery codes. Administrators only.',
        ],
        'modules' => [
            'manage' => 'Install, enable and disable modules.',
            'configure' => 'Settings of enabled modules. Does not allow installing or disabling them.',
        ],
        'pages' => [
            'manage' => 'Legal notice, privacy policy and "About us".',
        ],
        'footer' => [
            'manage' => 'Columns and blocks of the site footer, and names of the footer menus.',
        ],
        'profiles' => [
            'moderate' => 'Take away the "About me" text and the banner of the public profile of an account one may edit. The address does not change.',
        ],
        'bots' => [
            'manage' => 'See the bots of the modules and change their name and avatar.',
        ],
        'analytics' => [
            'configure' => 'Turn measuring the use of the site with Umami on or off, measure the panel or not and choose the pages with a heatmap.',
        ],
        'admin' => [
            'access' => 'Enter the admin panel.',
        ],
    ],

    'messages' => [
        'sync_started' => 'Syncing permissions...',
        'sync_completed' => 'Permissions synced successfully.',
        'permissions_created' => ':count permission(s) created.',
        'permissions_updated' => ':count permission(s) updated.',
        'roles_created' => ':count role(s) created.',
        'permissions_assigned' => 'Permissions assigned to default roles.',
        'no_changes' => 'No changes made.',
    ],

    'errors' => [
        'cannot_delete_base_role' => 'Cannot delete ":role": it is the base role of every account.',
        'cannot_restrict_role' => 'The ":role" role does not accept an association member requirement or a maximum number of people.',
        'cannot_require_two_factor' => 'The ":role" role cannot require two-factor authentication.',
        'role_holder_limit' => '[0,1] The role ":role" is already held by :holders. Take it from them before giving it to someone else.|[2,*] The role ":role" is already held by :holders. Take it from one of them before giving it to someone else.',
        'admin_only_permissions' => 'The ":role" role cannot hold these permissions, which belong to the administrator role alone: :permissions.',
        'role_grant_denied' => 'You cannot give or take these roles: :roles.',
    ],

    'member_role' => [
        'assigned' => '{1} :count user updated|[0,*] :count users updated',
        'would_assign' => '{1} :count user would be updated|[0,*] :count users would be updated',
        'missing' => 'The "member" role does not exist: create it (or run the seeders) before running this command.',
    ],
];
