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
        return view('reseller-navigation-settings', ['navigation' => PanelFeatureSettings::resellerNavigation()]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless(Schema::hasColumn(PanelFeatureSettings::TABLE, 'reseller_navigation'), 503);
        $rules = ['navigation' => ['required', 'array:'.implode(',', array_keys(PanelFeatureSettings::RESELLER_NAVIGATION))]];
        foreach (PanelFeatureSettings::RESELLER_NAVIGATION as $key => $item) {
            $rules['navigation.'.$key] = ['required', 'boolean'];
        }

        $navigation = array_map(fn ($enabled): bool => (bool) $enabled, $request->validate($rules)['navigation']);
        DB::table(PanelFeatureSettings::TABLE)->upsert([
            [
                'id' => 1,
                'mailing_lists_enabled' => true,
                'apps_enabled' => true,
                'reseller_navigation' => json_encode($navigation, JSON_THROW_ON_ERROR),
            ],
        ], ['id'], ['reseller_navigation']);

        return to_route('admin.resellers.navigation.edit')->with('panel_features_status', 'Reseller navigation saved.');
    }
}
