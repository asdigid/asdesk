<?php

namespace App\Http\Controllers;

use App\PanelFeatureSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResellerNavigationController extends Controller
{
    public function edit(): View
    {
        return view('reseller-navigation-settings', [
            'navigation' => PanelFeatureSettings::resellerNavigation(),
            'overselling' => PanelFeatureSettings::resellerOversellingEnabled(),
            'globalProvisioning' => array_intersect_key(PanelFeatureSettings::current(), array_flip(PanelFeatureSettings::RESELLER_PROVISIONING)),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless(Schema::hasColumn(PanelFeatureSettings::TABLE, 'reseller_navigation'), 503);
        $rules = ['navigation' => ['required', 'array:'.implode(',', array_keys(PanelFeatureSettings::RESELLER_NAVIGATION))]];
        foreach (PanelFeatureSettings::RESELLER_NAVIGATION as $key => $item) {
            $rules['navigation.'.$key] = ['required', 'boolean'];
        }

        $rules['overselling'] = ['sometimes', 'required', 'boolean'];
        foreach (PanelFeatureSettings::RESELLER_PROVISIONING as $field) {
            $rules[$field] = ['sometimes', 'required', 'boolean'];
        }
        $data = $request->validate($rules);
        $navigation = array_map(fn ($enabled): bool => (bool) $enabled, $data['navigation']);
        $settings = ['reseller_navigation' => json_encode($navigation, JSON_THROW_ON_ERROR)];
        if (array_key_exists('overselling', $data)) {
            abort_unless(Schema::hasColumn(PanelFeatureSettings::TABLE, 'reseller_overselling_enabled'), 503);
            $settings['reseller_overselling_enabled'] = (bool) $data['overselling'];
        }
        foreach (PanelFeatureSettings::RESELLER_PROVISIONING as $field) {
            if (array_key_exists($field, $data)) {
                abort_unless(Schema::hasColumn(PanelFeatureSettings::TABLE, $field), 503);
                $settings[$field] = (bool) $data[$field];
            }
        }
        DB::table(PanelFeatureSettings::TABLE)->upsert([
            [
                'id' => 1,
                'mailing_lists_enabled' => true,
                'apps_enabled' => true,
                ...$settings,
            ],
        ], ['id'], array_keys($settings));

        return to_route('admin.resellers.navigation.edit')->with('panel_features_status', 'Reseller settings saved.');
    }
}
