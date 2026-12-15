<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PanelFeatureSettings
{
    public const TABLE = 'asdig_panel_feature_settings';

    public const RESELLER_PROVISIONING = [
        'php_version' => 'reseller_php_version_enabled',
        'ssh' => 'reseller_ssh_enabled',
        'package_management' => 'reseller_package_management_enabled',
        'package' => 'reseller_package_assignment_enabled',
    ];

    public const RESELLER_NAVIGATION = [
        'dashboard' => ['Dashboard', 'Show reseller usage and the workspace overview.'],
        'accounts' => ['Accounts', 'Show the list of customer hosting accounts.'],
        'create' => ['Create Account', 'Show the Create Account button on the reseller accounts list.'],
        'packages' => ['Packages', 'Show hosting packages Admin has approved.'],
        'nameservers' => ['Nameservers', 'Show default nameserver settings.'],
        'ip' => ['IP Assignment', 'Show hosting IP information.'],
        'dns' => ['DNS', 'Show the shortcut to customer DNS zones.'],
        'ssl' => ['SSL', 'Show the shortcut to website certificates.'],
        'backups' => ['Backups & Restore', 'Show the shortcut to backup history and restore information.'],
        'operations' => ['Operation History', 'Show the shortcut to recent reseller operations.'],
        'support' => ['Support', 'Show the shortcut to customer tickets.'],
        'profile' => ['Account Settings', 'Show the shortcut to password settings.'],
    ];

    /** @return array<string, bool> */
    public static function resellerNavigation(): array
    {
        $defaults = array_fill_keys(array_keys(self::RESELLER_NAVIGATION), true);
        if (! Schema::hasColumn(self::TABLE, 'reseller_navigation')) {
            return $defaults;
        }

        $saved = json_decode(DB::table(self::TABLE)->where('id', 1)->value('reseller_navigation') ?? '{}', true);

        return array_replace($defaults, array_intersect_key($saved ?? [], $defaults));
    }

    public static function resellerOversellingEnabled(): bool
    {
        return ! Schema::hasColumn(self::TABLE, 'reseller_overselling_enabled')
            || (bool) (DB::table(self::TABLE)->where('id', 1)->value('reseller_overselling_enabled') ?? true);
    }

    public const WEBMAIL = [
        'sogo' => 'sogo_enabled',
        'webmail_lite' => 'webmail_lite_enabled',
        'snappymail' => 'snappymail_enabled',
    ];

    public const NEXT_PHASE = [
        'billing' => 'billing_enabled',
        'script-installer' => 'script_installer_enabled',
        'site-builder' => 'site_builder_enabled',
        'git-manager' => 'git_manager_enabled',
        'streaming-services' => 'streaming_services_enabled',
        'plugin-manager' => 'plugin_manager_enabled',
    ];

    /** @return list<string> */
    public static function availableNextPhaseFields(): array
    {
        return array_values(array_intersect(self::NEXT_PHASE, Schema::getColumnListing(self::TABLE)));
    }

    /** @return array<string, bool> */
    public static function current(): array
    {
        $settings = Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->find(1) : null;

        $features = [
            'mailing_lists_enabled' => (bool) ($settings->mailing_lists_enabled ?? true),
            'apps_enabled' => (bool) ($settings->apps_enabled ?? true),
            'resellers_enabled' => (bool) ($settings->resellers_enabled ?? true),
        ];
        foreach (self::RESELLER_PROVISIONING as $field) {
            $features[$field] = (bool) ($settings->{$field} ?? false);
        }
        foreach (self::WEBMAIL as $field) {
            $features[$field] = (bool) ($settings->{$field} ?? true);
        }
        foreach (self::NEXT_PHASE as $field) {
            $features[$field] = (bool) ($settings->{$field} ?? false);
        }

        return $features;
    }

    public static function emailGroups(): array
    {
        $groups = config('email-navigation.groups', []);
        $features = self::current();
        if (! $features['mailing_lists_enabled']) {
            unset($groups['accounts']['tabs']['mailing_lists']);
        }

        if (! array_filter(array_intersect_key($features, array_flip(self::WEBMAIL)))) {
            unset($groups['accounts']['tabs']['webmail']);
        }

        return $groups;
    }

    public static function adminGroups(): array
    {
        $groups = config('admin-navigation');
        $features = self::current();
        if (! $features['resellers_enabled']) {
            $groups = array_filter($groups, fn (array $group, string $key): bool => $key !== 'resellers'
                && ($group['sidebar_parent'] ?? null) !== 'resellers', ARRAY_FILTER_USE_BOTH);
        }

        foreach (self::NEXT_PHASE as $workspace => $setting) {
            if (! $features[$setting]) {
                unset($groups[$workspace]);
            }
        }

        if (! $features['apps_enabled']) {
            $groups['apps']['sidebar_self'] = false;
            $groups['apps']['items'] = [];
            if (array_intersect_key($groups, self::NEXT_PHASE) === []) {
                unset($groups['apps']);
            }
        }

        return $groups;
    }
}
