<?php

declare(strict_types=1);

return [
    // Status labels
    'status' => [
        'enabled' => 'Enabled',
        'disabled' => 'Disabled',
    ],

    // Command messages
    'commands' => [
        'list' => [
            'title' => 'Installed modules',
            'empty' => 'No modules installed.',
            'columns' => [
                'name' => 'Name',
                'version' => 'Version',
                'status' => 'Status',
                'author' => 'Author',
            ],
        ],
        'discover' => [
            'title' => 'Discovering modules...',
            'found' => ':count module(s) discovered.',
            'none' => 'No modules found.',
            'success' => 'Module :name discovered successfully.',
        ],
        'enable' => [
            'title' => 'Enabling module :name...',
            'success' => 'Module :name enabled successfully.',
            'already_enabled' => 'Module :name is already enabled.',
            'not_found' => 'Module :name not found.',
            'dependency_error' => 'Cannot enable module :name: :error',
        ],
        'disable' => [
            'title' => 'Disabling module :name...',
            'success' => 'Module :name disabled successfully.',
            'already_disabled' => 'Module :name is already disabled.',
            'not_found' => 'Module :name not found.',
            'dependency_error' => 'Cannot disable module :name: :error',
        ],
        'migrate' => [
            'title' => 'Running migrations for :name...',
            'success' => ':count migration(s) executed for :name.',
            'none' => 'No pending migrations for :name.',
            'not_found' => 'Module :name not found.',
        ],
    ],

    // Error messages
    'errors' => [
        'not_found' => 'Module :name not found.',
        'already_enabled' => 'Module :name is already enabled.',
        'already_disabled' => 'Module :name is already disabled.',
        'missing_dependency' => 'Module :name requires :dependency which is not available.',
        'version_mismatch' => 'Module :name requires :dependency version :required, but version :current is installed.',
        'dependent_modules' => 'Cannot disable module :name because it is required by: :dependents.',
        'circular_dependency' => 'Circular dependency detected: :cycle.',
        'invalid_manifest' => 'Invalid module.json for module :name: :error.',
        'cannot_uninstall_with_dependents' => 'Cannot uninstall module :name because it is required by: :dependents.',
        'uninstalled_notes_unreadable' => 'the data it would leave behind cannot be noted down. Check that the database migrations are up to date and try again. Nothing was deleted.',
        'installation_failed' => 'Failed to install module: :error.',
        'invalid_zip' => 'The file is not a valid ZIP.',
        'zip_too_large' => 'The ZIP file exceeds the limit of :limit MB.',
        'manifest_not_found' => 'module.json not found in the ZIP file.',
        'invalid_manifest_json' => 'module.json is not a valid JSON file.',
        'missing_manifest_field' => 'The :field field is required in module.json.',
        'module_already_exists' => 'A module with the name :name already exists.',
        'forbidden_module_name' => 'The name :name is reserved and cannot be used.',
        'module_not_installed' => 'Module :name is not installed. Use the install option instead.',
        'update_failed' => 'Failed to update module: :error.',
        'migration_violation' => 'Module :name contains forbidden operations in the migration :file: :violations',
        'seeder_violation' => 'Module :name contains forbidden operations in its seeder :file: :violations',
    ],

    // Module compatibility with this host (core, PHP, Laravel, Filament, extensions)
    'compatibility' => [
        'requirements' => [
            'core' => 'core',
            'php' => 'PHP',
            'laravel' => 'Laravel',
            'filament' => 'Filament',
            'extension' => 'extension',
            'manifest' => 'module.json',
        ],
        'reasons' => [
            'unsatisfied' => 'requires :requirement :required, installed :found',
            'missing_extension' => 'requires the PHP extension :required',
            'invalid_constraint' => 'invalid :requirement constraint: ":required"',
            'unknown_host_version' => 'requires :requirement :required and the installed version could not be determined',
            'manifest_missing' => 'module.json not found',
            'below_core_minimum' => 'this core requires version :required or later of the module, not :found',
            'not_utc_ready' => 'this module is not ready to store dates in UTC',
            'manifest_invalid' => 'module.json is not valid',
        ],
        'short' => [
            'unsatisfied' => 'requires :requirement :required',
        ],
        'badge' => 'Incompatible',
        'enable_blocked' => 'Cannot be enabled: :reasons',
        'banner' => '{1} An enabled module was not loaded because it is not compatible with this version:|[2,*] :count enabled modules were not loaded because they are not compatible with this version:',
        'cannot_seed' => 'Cannot run the seeders of :name on this server: :reasons',
        'banner_link' => 'View modules',
        'list' => [
            'yes' => 'yes',
            'no' => 'no: :reason',
        ],
    ],

    // Filament admin interface
    'filament' => [
        'page' => [
            'title' => 'Module management',
            'description' => 'Manage system modules: discover, install, enable/disable, and configure modules.',
            'navigation_label' => 'Modules',
            'navigation_group' => 'Administration',
        ],
        'filters' => [
            'all' => 'All',
            'enabled' => 'Enabled',
            'disabled' => 'Disabled',
        ],
        'search' => [
            'placeholder' => 'Search modules...',
        ],
        'actions' => [
            'discover' => 'Discover',
            'discover_tooltip' => 'Scan filesystem for new modules',
            'install' => 'Install',
            'install_tooltip' => 'Install a module from a ZIP file',
            'enable' => 'Enable',
            'enabling' => 'Enabling...',
            'disable' => 'Disable',
            'disabling' => 'Disabling...',
            'settings' => 'Settings',
            'uninstall' => 'Uninstall',
            'view_details' => 'View details',
            'hide_details' => 'Hide details',
        ],
        'card' => [
            'version' => 'Version',
            'author' => 'Author',
            'dependencies' => 'Dependencies',
            'no_dependencies' => 'No dependencies',
            'required_by' => 'Required by',
            'not_required' => 'Not required by other modules',
            'enabled_at' => 'Enabled on',
            'discovered_at' => 'Discovered on',
        ],
        'install_form' => [
            'title' => 'Install or update module',
            'description' => 'Upload a ZIP file containing the module to install or update.',
            'file_label' => 'ZIP file',
            'file_help' => 'Maximum :size MB. Must contain a valid module.json file.',
            'submit' => 'Install / update',
            'cancel' => 'Cancel',
            'maintenance_required' => 'Enable maintenance mode to install or update modules',
        ],
        'settings_page' => [
            'title' => ':name settings',
            'back' => 'Back to modules',
            'no_settings' => 'This module has no configuration options.',
            'module_disabled' => 'This module is disabled: enable it to configure it.',
            'save' => 'Save settings',
            'saved' => 'Settings saved successfully.',
        ],
        'notifications' => [
            'discovered' => ':count module(s) discovered.',
            'no_new_modules' => 'No new modules found.',
            'enabled' => 'Module ":name" enabled successfully.',
            'disabled' => 'Module ":name" disabled successfully.',
            'installed' => 'Module ":name" installed successfully.',
            'updated' => 'Module ":name" updated successfully to version :version.',
            'uninstalled' => 'Module ":name" uninstalled successfully.',
            'cannot_install' => 'Cannot install module: :error',
            'cannot_enable' => 'Cannot enable module: :error',
            'cannot_disable' => 'Cannot disable module: :error',
            'cannot_uninstall' => 'Cannot uninstall module: :error',
            'migrations_run' => ':count migration(s) executed.',
            'migrations_run_first_install' => 'Migrations have been executed.',
            'data_deleted' => 'Module data has been deleted.',
            'data_may_remain' => 'No table was deleted, so data of an earlier version may remain. The site will go on naming it when somebody\'s data is exported or erased. The help of this page explains how to solve it.',
            'incompatible' => 'Cannot enable :name: :reasons',
            'incompatible_package' => 'The package :name :version is not compatible: :reasons',
        ],
        'confirm' => [
            'uninstall_title' => 'Uninstall module?',
            'uninstall_description' => 'This action will permanently delete the :name module and all its files. This action cannot be undone.',
            'uninstall_confirm' => 'Yes, uninstall',
            'uninstall_cancel' => 'Cancel',
            'delete_data_label' => 'Also delete module data',
            'delete_data_help' => 'If checked, the tables and data created by the module will be deleted. If unchecked, the data will be preserved in case you want to reinstall the module in the future.',
            'personal_data_warning' => 'This module may keep personal data. If you keep it, it will be left out of personal data exports and erasures until you install and enable the module again.',
        ],
        'empty' => [
            'title' => 'No modules',
            'description' => 'No modules found. Click "Discover" to scan the filesystem for modules or "Install" to add a new one.',
        ],
    ],
];
