<?php

namespace App;

use App\Contracts\PanelFeatureProvider;
use App\Contracts\PanelFeatureSettingsProvider;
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

    public static function moduleInstalled(string $module): bool
    {
        return app(PanelModuleRegistry::class)->find($module) !== null;
    }

    /** @return list<string> */
    public static function availableNextPhaseFields(): array
    {
        return array_values(array_intersect(self::NEXT_PHASE, Schema::getColumnListing(self::TABLE)));
    }

    /** @return array<string, array<string, array{0: string, 1: string}>> */
    public static function featureGroups(): array
    {
        $groups = [
            'Optional features' => [
                'sogo_enabled' => ['SOGo', 'Allow browser access to SOGo.'],
                'webmail_lite_enabled' => ['WebMail Lite', 'Allow browser access to WebMail Lite.'],
                'snappymail_enabled' => ['SnappyMail', 'Allow browser access to SnappyMail.'],
            ],
        ];

        foreach (app()->tagged(PanelFeatureSettingsProvider::class) as $provider) {
            foreach ($provider->featureSettings() as $group => $settings) {
                $groups[$group] = array_replace($groups[$group] ?? [], $settings);
            }
        }

        return $groups;
    }

    /** @return list<string> */
    public static function settingKeys(): array
    {
        $keys = array_values(self::WEBMAIL);
        foreach (self::featureGroups() as $settings) {
            $keys = [...$keys, ...array_keys($settings)];
        }

        return array_values(array_unique($keys));
    }

    /** @return array<string, string> */
    public static function workspaceSettings(): array
    {
        $settings = [];
        foreach (app()->tagged(PanelFeatureSettingsProvider::class) as $provider) {
            $settings = array_replace($settings, $provider->workspaceSettings());
        }

        return $settings;
    }

    /** @return list<string> */
    public static function availableFeatureFields(): array
    {
        if (! Schema::hasTable(self::TABLE)) {
            return [];
        }

        return array_values(array_intersect(self::settingKeys(), Schema::getColumnListing(self::TABLE)));
    }

    /** @return array<string, bool> */
    public static function current(): array
    {
        $settings = Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->find(1) : null;
        $features = [];
        foreach (self::WEBMAIL as $field) {
            $features[$field] = (bool) ($settings->{$field} ?? true);
        }
        foreach (app()->tagged(PanelFeatureProvider::class) as $provider) {
            $features = array_replace($features, $provider->features($settings));
        }

        return $features;
    }

    public static function emailGroups(): array
    {
        $groups = config('email-navigation.groups', []);
        $features = self::current();
        foreach (app()->tagged(PanelFeatureSettingsProvider::class) as $provider) {
            foreach ($provider->emailTabSettings() as $tab => $setting) {
                if (! ($features[$setting] ?? false)) {
                    foreach ($groups as &$group) {
                        unset($group['tabs'][$tab]);
                    }
                    unset($group);
                }
            }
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
        foreach (self::workspaceSettings() as $workspace => $setting) {
            if (! ($features[$setting] ?? false)) {
                unset($groups[$workspace]);
            }
        }

        $navigationGroupSettings = [];
        foreach (app()->tagged(PanelFeatureSettingsProvider::class) as $provider) {
            foreach ($provider->navigationGroupSettings() as $groupKey => $setting) {
                $navigationGroupSettings[$groupKey][] = $setting;
            }
        }
        foreach ($navigationGroupSettings as $groupKey => $settings) {
            if (collect($settings)->contains(static fn (string $setting): bool => $features[$setting] ?? false)) {
                continue;
            }

            $groups[$groupKey]['sidebar_self'] = false;
            $groups[$groupKey]['items'] = [];
            $hasEnabledChildren = collect($groups)->contains(
                static fn (array $group, string $key): bool => $key !== $groupKey && ($group['sidebar_parent'] ?? null) === $groupKey,
            );
            if (! $hasEnabledChildren) {
                unset($groups[$groupKey]);
            }
        }

        return self::orderAdminGroups($groups);
    }

    /** @param array<string, array<string, mixed>> $groups
     * @return array<string, array<string, mixed>>
     */
    private static function orderAdminGroups(array $groups): array
    {
        $ordered = [];
        $remaining = $groups;

        do {
            $progress = false;
            foreach ($remaining as $key => $group) {
                $after = $group['sidebar_after'] ?? null;
                if ($after !== null && ! array_key_exists($after, $ordered)) {
                    continue;
                }

                unset($group['sidebar_after']);
                if ($after === null) {
                    $ordered[$key] = $group;
                } else {
                    $keys = array_keys($ordered);
                    $position = array_search($after, $keys, true);
                    $ordered = array_slice($ordered, 0, $position + 1, true)
                        + [$key => $group]
                        + array_slice($ordered, $position + 1, null, true);
                }

                unset($remaining[$key]);
                $progress = true;
            }
        } while ($progress && $remaining !== []);

        foreach ($remaining as $key => $group) {
            unset($group['sidebar_after']);
            $ordered[$key] = $group;
        }

        return $ordered;
    }
}
