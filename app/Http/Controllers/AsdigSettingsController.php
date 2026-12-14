<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\DatabaseEngineSettings;
use App\Models\MailResource;
use App\OutboundMail;
use App\Support\SupportSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
            ? $settings['database_engines'] ?? [] : null;

        $queued = DB::transaction(function () use ($settings, $selection, $request): bool {
            $worker = DB::table('server_settings_states')->where('id', 1)->lockForUpdate()->first();
            $enabled = array_keys(DatabaseEngineSettings::tabs());
            $additions = $selection === null ? [] : array_values(array_diff($selection, $enabled));

            if ($selection !== null && DB::table('server_settings_operations')
                ->where('action', 'database_engine_install')->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['database_engines' => 'Database setup is already running.'])->errorBag('generalSettings');
            }
            if ($additions !== [] && ($worker === null || DB::table('server_settings_operations')
                ->whereIn('status', ['queued', 'running'])->exists())) {
                throw ValidationException::withMessages(['database_engines' => 'Wait for the server settings worker to become available.'])->errorBag('generalSettings');
            }

            DB::table('asdig_general_settings_revisions')->insert([
                'administrator_email' => $settings['administrator_email'],
                'database_engines' => $selection === null ? null : json_encode(array_values(array_intersect($selection, $enabled)), JSON_THROW_ON_ERROR),
                'saved_by' => $request->user()->id,
                'created_at' => now(),
            ]);

            if ($additions === []) {
                return false;
            }

            DB::table('server_settings_operations')->insert([
                'requested_by' => $request->user()->id,
                'action' => 'database_engine_install',
                'status' => 'queued',
                'stage' => 'queued',
                'message' => 'Database setup is queued.',
                'payload' => json_encode(['engines' => $additions], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            WorkerWake::afterCommit('server-settings');

            return true;
        });

        return redirect()->route('admin.asdig-settings.index', 'general')
            ->with('general_settings_status', $queued ? 'Database setup queued. You can leave this page while it runs.' : 'General settings saved.');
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
            'databaseEngineSetup' => $section === 'general' ? DB::table('server_settings_operations')->where('action', 'database_engine_install')->latest('id')->first() : null,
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
