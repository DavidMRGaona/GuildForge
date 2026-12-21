<?php

declare(strict_types=1);

namespace App\Infrastructure\Authorization;

use App\Application\Authorization\DTOs\PermissionDefinitionDTO;
use App\Application\SystemErrors\Services\SystemErrorsInterface;

final class CorePermissionDefinitions
{
    /**
     * Get all core permission definitions.
     *
     * @return array<PermissionDefinitionDTO>
     */
    public static function all(): array
    {
        return [
            // Events
            new PermissionDefinitionDTO(
                key: 'events.view_any',
                label: __('authorization.permissions.events.view_any'),
                resource: 'events',
                action: 'view_any',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'events.view',
                label: __('authorization.permissions.events.view'),
                resource: 'events',
                action: 'view',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'events.create',
                label: __('authorization.permissions.events.create'),
                resource: 'events',
                action: 'create',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'events.update',
                label: __('authorization.permissions.events.update'),
                resource: 'events',
                action: 'update',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'events.delete',
                label: __('authorization.permissions.events.delete'),
                resource: 'events',
                action: 'delete',
                defaultRoles: ['editor'],
            ),
            // Proposals from the web (core#570)
            new PermissionDefinitionDTO(
                key: 'events.propose',
                label: __('authorization.permissions.events.propose'),
                resource: 'events',
                action: 'propose',
                description: __('authorization.permission_descriptions.events.propose'),
            ),
            new PermissionDefinitionDTO(
                key: 'events.review',
                label: __('authorization.permissions.events.review'),
                resource: 'events',
                action: 'review',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'events.publish_proposals_directly',
                label: __('authorization.permissions.events.publish_proposals_directly'),
                resource: 'events',
                action: 'publish_proposals_directly',
                description: __('authorization.permission_descriptions.events.publish_proposals_directly'),
            ),

            // Articles
            new PermissionDefinitionDTO(
                key: 'articles.view_any',
                label: __('authorization.permissions.articles.view_any'),
                resource: 'articles',
                action: 'view_any',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'articles.view',
                label: __('authorization.permissions.articles.view'),
                resource: 'articles',
                action: 'view',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'articles.create',
                label: __('authorization.permissions.articles.create'),
                resource: 'articles',
                action: 'create',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'articles.update',
                label: __('authorization.permissions.articles.update'),
                resource: 'articles',
                action: 'update',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'articles.delete',
                label: __('authorization.permissions.articles.delete'),
                resource: 'articles',
                action: 'delete',
                defaultRoles: ['editor'],
            ),
            // Proposals from the web (core#570)
            new PermissionDefinitionDTO(
                key: 'articles.propose',
                label: __('authorization.permissions.articles.propose'),
                resource: 'articles',
                action: 'propose',
                description: __('authorization.permission_descriptions.articles.propose'),
            ),
            new PermissionDefinitionDTO(
                key: 'articles.review',
                label: __('authorization.permissions.articles.review'),
                resource: 'articles',
                action: 'review',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'articles.publish_proposals_directly',
                label: __('authorization.permissions.articles.publish_proposals_directly'),
                resource: 'articles',
                action: 'publish_proposals_directly',
                description: __('authorization.permission_descriptions.articles.publish_proposals_directly'),
            ),

            // Galleries
            new PermissionDefinitionDTO(
                key: 'galleries.view_any',
                label: __('authorization.permissions.galleries.view_any'),
                resource: 'galleries',
                action: 'view_any',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'galleries.view',
                label: __('authorization.permissions.galleries.view'),
                resource: 'galleries',
                action: 'view',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'galleries.create',
                label: __('authorization.permissions.galleries.create'),
                resource: 'galleries',
                action: 'create',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'galleries.update',
                label: __('authorization.permissions.galleries.update'),
                resource: 'galleries',
                action: 'update',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'galleries.delete',
                label: __('authorization.permissions.galleries.delete'),
                resource: 'galleries',
                action: 'delete',
                defaultRoles: ['editor'],
            ),

            // Users
            new PermissionDefinitionDTO(
                key: 'users.view_any',
                label: __('authorization.permissions.users.view_any'),
                resource: 'users',
                action: 'view_any',
            ),
            new PermissionDefinitionDTO(
                key: 'users.view',
                label: __('authorization.permissions.users.view'),
                resource: 'users',
                action: 'view',
            ),
            new PermissionDefinitionDTO(
                key: 'users.create',
                label: __('authorization.permissions.users.create'),
                resource: 'users',
                action: 'create',
            ),
            new PermissionDefinitionDTO(
                key: 'users.update',
                label: __('authorization.permissions.users.update'),
                resource: 'users',
                action: 'update',
            ),
            new PermissionDefinitionDTO(
                key: 'users.delete',
                label: __('authorization.permissions.users.delete'),
                resource: 'users',
                action: 'delete',
            ),

            // Roles
            new PermissionDefinitionDTO(
                key: 'roles.view_any',
                label: __('authorization.permissions.roles.view_any'),
                resource: 'roles',
                action: 'view_any',
            ),
            new PermissionDefinitionDTO(
                key: 'roles.view',
                label: __('authorization.permissions.roles.view'),
                resource: 'roles',
                action: 'view',
            ),
            new PermissionDefinitionDTO(
                key: 'roles.create',
                label: __('authorization.permissions.roles.create'),
                resource: 'roles',
                action: 'create',
            ),
            new PermissionDefinitionDTO(
                key: 'roles.update',
                label: __('authorization.permissions.roles.update'),
                resource: 'roles',
                action: 'update',
            ),
            new PermissionDefinitionDTO(
                key: 'roles.delete',
                label: __('authorization.permissions.roles.delete'),
                resource: 'roles',
                action: 'delete',
            ),

            // Hero slides
            new PermissionDefinitionDTO(
                key: 'hero_slides.view_any',
                label: __('authorization.permissions.hero_slides.view_any'),
                resource: 'hero_slides',
                action: 'view_any',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'hero_slides.create',
                label: __('authorization.permissions.hero_slides.create'),
                resource: 'hero_slides',
                action: 'create',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'hero_slides.update',
                label: __('authorization.permissions.hero_slides.update'),
                resource: 'hero_slides',
                action: 'update',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'hero_slides.delete',
                label: __('authorization.permissions.hero_slides.delete'),
                resource: 'hero_slides',
                action: 'delete',
                defaultRoles: ['editor'],
            ),

            // Tags
            new PermissionDefinitionDTO(
                key: 'tags.view_any',
                label: __('authorization.permissions.tags.view_any'),
                resource: 'tags',
                action: 'view_any',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'tags.create',
                label: __('authorization.permissions.tags.create'),
                resource: 'tags',
                action: 'create',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'tags.update',
                label: __('authorization.permissions.tags.update'),
                resource: 'tags',
                action: 'update',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'tags.delete',
                label: __('authorization.permissions.tags.delete'),
                resource: 'tags',
                action: 'delete',
                defaultRoles: ['editor'],
            ),

            // Navigation menu: site structure, admin only unless granted in Roles
            new PermissionDefinitionDTO(
                key: 'menu_items.view_any',
                label: __('authorization.permissions.menu_items.view_any'),
                resource: 'menu_items',
                action: 'view_any',
            ),
            new PermissionDefinitionDTO(
                key: 'menu_items.view',
                label: __('authorization.permissions.menu_items.view'),
                resource: 'menu_items',
                action: 'view',
            ),
            new PermissionDefinitionDTO(
                key: 'menu_items.create',
                label: __('authorization.permissions.menu_items.create'),
                resource: 'menu_items',
                action: 'create',
            ),
            new PermissionDefinitionDTO(
                key: 'menu_items.update',
                label: __('authorization.permissions.menu_items.update'),
                resource: 'menu_items',
                action: 'update',
            ),
            new PermissionDefinitionDTO(
                key: 'menu_items.delete',
                label: __('authorization.permissions.menu_items.delete'),
                resource: 'menu_items',
                action: 'delete',
            ),

            // Settings
            new PermissionDefinitionDTO(
                key: 'settings.manage',
                label: __('authorization.permissions.settings.manage'),
                resource: 'settings',
                action: 'manage',
                description: __('authorization.permission_descriptions.settings.manage'),
            ),
            new PermissionDefinitionDTO(
                key: 'settings.maintenance',
                label: __('authorization.permissions.settings.maintenance'),
                resource: 'settings',
                action: 'maintenance',
            ),

            // Retention periods of the privacy policy (core#1056): admin only (AdminOnlyPermissionRule::CORE_KEYS),
            // since switching one off keeps personal data without a limit
            new PermissionDefinitionDTO(
                key: 'privacy.manage',
                label: __('authorization.permissions.privacy.manage'),
                resource: 'privacy',
                action: 'manage',
                description: __('authorization.permission_descriptions.privacy.manage'),
                adminOnly: true,
            ),

            // Server errors (core#955): no default role, granted by hand in the role editor
            new PermissionDefinitionDTO(
                key: SystemErrorsInterface::PERMISSION,
                label: __('authorization.permissions.system_errors.view'),
                resource: 'system_errors',
                action: 'view',
                description: __('authorization.permission_descriptions.system_errors.view'),
            ),

            // Updates
            new PermissionDefinitionDTO(
                key: 'updates.apply',
                label: __('authorization.permissions.updates.apply'),
                resource: 'updates',
                action: 'apply',
                adminOnly: true,
            ),

            // Mail
            new PermissionDefinitionDTO(
                key: 'mail.configure',
                label: __('authorization.permissions.mail.configure'),
                resource: 'mail',
                action: 'configure',
            ),
            new PermissionDefinitionDTO(
                key: 'mail.view_stats',
                label: __('authorization.permissions.mail.view_stats'),
                resource: 'mail',
                action: 'view_stats',
            ),
            // Editable mail content (core#1005): suggested for editors, granted by hand on existing sites
            new PermissionDefinitionDTO(
                key: 'mail.manage_content',
                label: __('authorization.permissions.mail.manage_content'),
                resource: 'mail',
                action: 'manage_content',
                defaultRoles: ['editor'],
                description: __('authorization.permission_descriptions.mail.manage_content'),
            ),

            // Search
            new PermissionDefinitionDTO(
                key: 'search.view_stats',
                label: __('authorization.permissions.search.view_stats'),
                resource: 'search',
                action: 'view_stats',
                defaultRoles: ['editor'],
            ),

            // Media library
            new PermissionDefinitionDTO(
                key: 'media.view_any',
                label: __('authorization.permissions.media.view_any'),
                resource: 'media',
                action: 'view_any',
                defaultRoles: ['editor'],
            ),
            new PermissionDefinitionDTO(
                key: 'media.delete',
                label: __('authorization.permissions.media.delete'),
                resource: 'media',
                action: 'delete',
            ),

            // Knowledge base
            new PermissionDefinitionDTO(
                key: 'knowledge.manage',
                label: __('authorization.permissions.knowledge.manage'),
                resource: 'knowledge',
                action: 'manage',
                defaultRoles: ['editor'],
                description: __('authorization.permission_descriptions.knowledge.manage'),
            ),

            // Modules
            new PermissionDefinitionDTO(
                key: 'modules.manage',
                label: __('authorization.permissions.modules.manage'),
                resource: 'modules',
                action: 'manage',
                description: __('authorization.permission_descriptions.modules.manage'),
                adminOnly: true,
            ),
            new PermissionDefinitionDTO(
                key: 'modules.configure',
                label: __('authorization.permissions.modules.configure'),
                resource: 'modules',
                action: 'configure',
                description: __('authorization.permission_descriptions.modules.configure'),
            ),

            // Dashboard
            new PermissionDefinitionDTO(
                key: 'dashboard.configure',
                label: __('authorization.permissions.dashboard.configure'),
                resource: 'dashboard',
                action: 'configure',
            ),

            // Legal and about pages
            new PermissionDefinitionDTO(
                key: 'pages.manage',
                label: __('authorization.permissions.pages.manage'),
                resource: 'pages',
                action: 'manage',
                description: __('authorization.permission_descriptions.pages.manage'),
            ),

            // Configurable footer (core#697)
            new PermissionDefinitionDTO(
                key: 'footer.manage',
                label: __('authorization.permissions.footer.manage'),
                resource: 'footer',
                action: 'manage',
                defaultRoles: ['editor'],
                description: __('authorization.permission_descriptions.footer.manage'),
            ),

            // Role assignment
            new PermissionDefinitionDTO(
                key: 'users.assign_roles',
                label: __('authorization.permissions.users.assign_roles'),
                resource: 'users',
                action: 'assign_roles',
                description: __('authorization.permission_descriptions.users.assign_roles'),
            ),

            // Impersonation: admin only (AdminOnlyPermissionRule::CORE_KEYS)
            new PermissionDefinitionDTO(
                key: 'users.impersonate',
                label: __('authorization.permissions.users.impersonate'),
                resource: 'users',
                action: 'impersonate',
                description: __('authorization.permission_descriptions.users.impersonate'),
            ),

            // Resetting two-factor authentication (core#771): admin only (AdminOnlyPermissionRule::CORE_KEYS),
            // since in other hands it would be a way to take over an account
            new PermissionDefinitionDTO(
                key: 'users.reset_two_factor',
                label: __('authorization.permissions.users.reset_two_factor'),
                resource: 'users',
                action: 'reset_two_factor',
                description: __('authorization.permission_descriptions.users.reset_two_factor'),
            ),

            // Public profile moderation (core#746): no default role, granted by hand in the role editor
            new PermissionDefinitionDTO(
                key: 'profiles.moderate',
                label: __('authorization.permissions.profiles.moderate'),
                resource: 'profiles',
                action: 'moderate',
                description: __('authorization.permission_descriptions.profiles.moderate'),
            ),

            // Reported private messages (core#906): no default role, granted by hand in the role editor
            new PermissionDefinitionDTO(
                key: 'messages.moderate',
                label: __('authorization.permissions.messages.moderate'),
                resource: 'messages',
                action: 'moderate',
                description: __('authorization.permission_descriptions.messages.moderate'),
            ),

            // Bots of the modules (core#875): no default role, granted by hand in the role editor
            new PermissionDefinitionDTO(
                key: 'bots.manage',
                label: __('authorization.permissions.bots.manage'),
                resource: 'bots',
                action: 'manage',
                description: __('authorization.permission_descriptions.bots.manage'),
            ),

            // Usage analytics (core#942): no default role, granted by hand in the role editor
            new PermissionDefinitionDTO(
                key: 'analytics.configure',
                label: __('authorization.permissions.analytics.configure'),
                resource: 'analytics',
                action: 'configure',
                description: __('authorization.permission_descriptions.analytics.configure'),
            ),

            // Admin panel access
            new PermissionDefinitionDTO(
                key: 'admin.access',
                label: __('authorization.permissions.admin.access'),
                resource: 'admin',
                action: 'access',
                defaultRoles: ['editor'],
                description: __('authorization.permission_descriptions.admin.access'),
            ),
        ];
    }

    /**
     * Get permission definitions grouped by resource.
     *
     * @return array<string, array<PermissionDefinitionDTO>>
     */
    public static function grouped(): array
    {
        $grouped = [];
        foreach (self::all() as $permission) {
            $grouped[$permission->resource][] = $permission;
        }

        return $grouped;
    }
}
