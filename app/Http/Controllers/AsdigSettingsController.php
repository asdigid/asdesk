<?php

namespace App\Http\Controllers;

use App\DatabaseEngineSettings;
use App\Models\MailResource;
use App\OutboundMail;
use App\Support\SupportSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AsdigSettingsController extends Controller
{
    public function saveSupportEmail(Request $request): RedirectResponse
    {
        $input = $request->validateWithBag('supportEmail', [
            'support_email' => ['present', 'nullable', 'email', 'max:254'],
        ]);

        DB::table('asdig_support_settings')->upsert(
            [['id' => 1, 'inbox' => $input['support_email']]],
            ['id'],
            ['inbox'],
        );

        return redirect()->route('admin.asdig-settings.index', 'outbound-mail')
            ->with('support_email_status', 'Support email saved.');
    }

    public function saveGeneral(Request $request): RedirectResponse
    {
        $settings = $request->validateWithBag('generalSettings', [
            'administrator_email' => ['present', 'nullable', 'email', 'max:254'],
            'database_engines_present' => ['sometimes', 'accepted'],
            'database_engines' => ['sometimes', 'array', 'list', 'max:2'],
            'database_engines.*' => ['string', 'distinct', Rule::in(array_keys(DatabaseEngineSettings::OPTIONAL))],
        ]);

        $selection = isset($settings['database_engines_present']) || array_key_exists('database_engines', $settings)
            ? json_encode($settings['database_engines'] ?? [], JSON_THROW_ON_ERROR) : null;

        DB::table('asdig_general_settings_revisions')->insert([
            'administrator_email' => $settings['administrator_email'],
            'database_engines' => $selection,
            'saved_by' => $request->user()->id,
            'created_at' => now(),
        ]);

        return redirect()->route('admin.asdig-settings.index', 'general')->with('general_settings_status', 'General settings saved.');
    }

    public static function administratorContact(): ?\stdClass
    {
        return DB::table('asdig_general_settings_revisions as r')->leftJoin('users as u', 'u.id', '=', 'r.saved_by')
            ->latest('r.id')->first(['r.administrator_email', 'r.created_at', 'u.name as saved_by_name']);
    }

    public function index(string $section = 'general'): View|Response
    {
        if ($section === 'api-manager') {
            return app(AdminApiManagerController::class)->index();
        }

        $state = DB::table('server_settings_states')->find(1);
        $facts = $state ? json_decode($state->facts, true, flags: JSON_THROW_ON_ERROR) : [];
        $administratorContact = in_array($section, ['general', 'outbound-mail'], true)
            ? self::administratorContact() : null;
        $administratorEmail = $administratorContact?->administrator_email;
        $smtpUsername = $section === 'outbound-mail' && $administratorEmail
            ? MailResource::query()->where('kind', 'mailbox')->where('name', strtolower($administratorEmail))
                ->where('present', true)->where('status', 'active')->value('name')
            : null;

        return view('asdig-settings', [
            'section' => $section,
            'supportEmail' => $section === 'outbound-mail' ? SupportSettings::inbox() : null,
            'outboundMail' => $section === 'outbound-mail' ? OutboundMail::settings() : null,
            'administratorContact' => $administratorContact,
            'databaseEngineOptions' => DatabaseEngineSettings::OPTIONAL,
            'databaseEngineTabs' => $section === 'general' ? DatabaseEngineSettings::tabs() : [],
            'smtpHostname' => $facts['smtp_hostname'] ?? $facts['hostname'] ?? null,
            'smtpUsername' => $smtpUsername,
            'checkedAt' => $state?->checked_at,
            'hostname' => $facts['hostname'] ?? null,
            'primaryIp' => $facts['primary_ip'] ?? null,
            'serverTimezone' => $facts['timezone'] ?? null,
            'network' => $facts['network'] ?? null,
        ]);
    }
}
