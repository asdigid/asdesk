<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PanelFeatureSettings
{
    public const TABLE = 'asdig_panel_feature_settings';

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
