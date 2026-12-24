<?php

namespace App\Http\Controllers;

use App\PanelFeatureSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PanelFeatureSettingsController extends Controller
{
    public function authorizeWebmail(Request $request, string $provider): Response
    {
        abort_unless(in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true), 403);

        $setting = PanelFeatureSettings::WEBMAIL[$provider];
        $enabled = PanelFeatureSettings::current()[$setting];

        return response('', $enabled ? 204 : 403)->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->save($this->validateFeatures($request));

        return redirect()->route('admin.asdig-settings.index', 'features')
            ->with('panel_features_status', 'Feature settings saved.');
    }

    public function storeGeneral(Request $request, AsdigSettingsController $generalSettings): RedirectResponse
    {
        if (! $request->hasAny(PanelFeatureSettings::settingKeys())) {
            return $generalSettings->saveGeneral($request);
        }

        $features = $this->validateFeatures($request);

        return DB::transaction(function () use ($request, $generalSettings, $features): RedirectResponse {
            $this->save($features);

            return $generalSettings->saveGeneral($request);
        });
    }

    private function validateFeatures(Request $request): array
    {
        abort_unless(Schema::hasTable(PanelFeatureSettings::TABLE), 503);

        $columns = Schema::getColumnListing(PanelFeatureSettings::TABLE);
        $rules = [];
        foreach (PanelFeatureSettings::settingKeys() as $field) {
            if (in_array($field, $columns, true)) {
                $rules[$field] = ['sometimes', 'required', 'boolean'];
            }
        }

        return $request->validateWithBag('panelFeatures', $rules);
    }

    private function save(array $settings): void
    {
        DB::table(PanelFeatureSettings::TABLE)->upsert(
            [['id' => 1, ...$settings]],
            ['id'],
            array_keys($settings),
        );

    }
}
