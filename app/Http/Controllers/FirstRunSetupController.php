<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\Rule;

class FirstRunSetupController extends Controller
{
    private const STEPS = ['Server details', 'Nameservers', 'Hosting readiness', 'First hosting account'];

    public function show(Request $request): View|JsonResponse
    {
        if ($request->boolean('provisioning_status')) {
            return response()->json([
                'available' => $this->accountWakeAvailable(),
                'state' => $this->accountSetupState(),
            ]);
        }

        $request->session()->put('asdesk.first-run.offered', true);
        $progress = Cache::get($this->progressKey($request), []);
        $state = DB::table('server_settings_states')->find(1);
        $facts = json_decode($state->facts ?? '{}', true);
        $ipv4 = filter_var($facts['primary_ip'] ?? parse_url(config('app.url'), PHP_URL_HOST), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        $setup = $this->latestCheck('dns_nameserver_setup');
        $health = $this->latestCheck('dns_health');
        $dnsHealth = json_decode($health->result ?? '{}', true);

        return view('first-run-setup', [
            'steps' => self::STEPS,
            'step' => $progress['step'] ?? 1,
            'domain' => $progress['domain'] ?? '',
            'hostname' => $facts['hostname'] ?? gethostname(),
            'ipv4' => $ipv4,
            'defaultNameserverIpv4' => filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) ?: '',
            'settingsWorkerReported' => $state !== null,
            'mailSetupContact' => Cache::get('asdesk.mail.certificate_contact', ''),
            'nameserverPair' => json_decode($setup->result ?? '{}', true)['nameserver_pair'] ?? [],
            'publicReport' => $progress['public_dns'] ?? [],
            'dnsHealthy' => ($dnsHealth['configuration'] ?? false) && ($dnsHealth['control_channel'] ?? false),
            'dnsCheckedAt' => $health?->finished_at,
            'accountWakeAvailable' => $this->accountWakeAvailable(),
            'accountSetupState' => $this->accountSetupState(),
        ]);
    }

    public function update(Request $request, MailManagerController $mail): RedirectResponse
    {
        $key = $this->progressKey($request);
        $progress = Cache::get($key, []);
        $step = $progress['step'] ?? 1;
        $input = $request->validate([
            'direction' => ['required', Rule::in(['back', 'next', 'later', 'check-dns', 'save-certificate-email', 'finish', 'create'])],
            'certificate_email' => ['exclude_unless:direction,save-certificate-email', 'required', 'email:rfc', 'max:254', 'regex:/\A[A-Za-z0-9._+%\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,63}\z/'],
            'domain' => ['nullable', 'string', 'max:253', 'regex:/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/i'],
        ]);
        if ($step === 2 && array_key_exists('domain', $input)) {
            $domain = strtolower($input['domain'] ?? '');
            if ($domain !== ($progress['domain'] ?? '')) {
                unset($progress['public_dns']);
            }
            $progress['domain'] = $domain;
        }

        $direction = $input['direction'];
        if ($direction === 'save-certificate-email') {
            abort_unless($step === 1, 422);
            if (gethostname() === 'jkt.asdesk.web.id') {
                $operation = $mail->queueManagedMailSetup($request->user()->id, $input['certificate_email'], firstRun: true);
                if ($operation !== null) {
                    return to_route('admin.first-run.show')->with('mail_setup_operation', $operation->id);
                }
            } else {
                Cache::forever('asdesk.mail.certificate_contact', $input['certificate_email']);
            }

            return to_route('admin.first-run.show')->with('certificate_contact_saved', true);
        }
        if ($direction === 'check-dns') {
            abort_unless($step === 3 && ! empty($progress['domain']), 422);
            $progress['public_dns'] = $this->checkPublicDns($progress['domain']);
        }
        if (in_array($direction, ['finish', 'create'], true)) {
            abort_unless($step === count(self::STEPS), 422);
            if ($direction === 'create' && ! $this->accountWakeAvailable()) {
                return to_route('admin.first-run.show')->withErrors([
                    'provisioning' => 'Enable account provisioning and reload this step before creating an account.',
                ]);
            }
            Cache::forever('asdesk.first-run.completed', true);
        }

        $progress['step'] = match ($direction) {
            'back' => max(1, $step - 1),
            'next' => min(count(self::STEPS), $step + 1),
            default => $step,
        };
        Cache::forever($key, $progress);

        return match ($direction) {
            'create' => to_route('admin.hosting-accounts.create', ['primary_domain' => $progress['domain'] ?? '']),
            'finish', 'later' => to_route('admin.dashboard'),
            default => to_route('admin.first-run.show'),
        };
    }

    private function accountWakeAvailable(): bool
    {
        $path = rtrim(config('queue.asdig_wake_directory', '/run/asdesk-queue'), '/').'/accounts';

        return is_file($path) && ! is_link($path) && is_writable($path);
    }

    private function accountSetupState(): string
    {
        $path = config('asdesk.account_setup_status_path', '/var/lib/asdesk-account-setup/status');
        $state = is_readable($path) ? trim((string) @file_get_contents($path, length: 32)) : '';

        return in_array($state, ['waiting', 'running', 'failed', 'ready'], true) ? $state : 'manual';
    }

    private function checkPublicDns(string $domain): array
    {
        $setup = $this->latestCheck('dns_nameserver_setup');
        $pair = json_decode($setup->result ?? '{}', true)['nameserver_pair'] ?? [];
        $expected = array_map(static fn (array $entry): string => strtolower(rtrim($entry['name'], '.')), $pair);
        sort($expected);

        $checkedAt = now()->utc()->format('d M Y H:i').' UTC';
        try {
            $lookup = Process::timeout(5)->run([PHP_BINDIR.'/php', '-r', <<<'CODE'
$records = @dns_get_record($argv[1].'.', DNS_NS);
if ($records === false) {
    exit(1);
}
echo json_encode(array_values(array_unique(array_map(
    static fn (array $record): string => strtolower(rtrim($record['target'], '.')),
    $records
))), JSON_THROW_ON_ERROR);
CODE, '--', $domain]);
        } catch (ProcessTimedOutException) {
            return ['status' => 'unavailable', 'checked_at' => $checkedAt];
        }
        $nameservers = $lookup->successful() ? json_decode($lookup->output(), true) : null;
        if (! is_array($nameservers)) {
            return ['status' => 'unavailable', 'checked_at' => $checkedAt];
        }
        sort($nameservers);

        return [
            'status' => match (true) {
                $nameservers === [] => 'empty',
                $expected === [] => 'no_defaults',
                $nameservers === $expected => 'match',
                default => 'mismatch',
            },
            'nameservers' => $nameservers,
            'checked_at' => $checkedAt,
        ];
    }

    private function progressKey(Request $request): string
    {
        return 'asdesk.first-run.progress.'.$request->user()->getAuthIdentifier();
    }

    private function latestCheck(string $action): ?object
    {
        return DB::table('server_settings_operations')->where('action', $action)
            ->where('status', 'succeeded')->whereNotNull('result')->latest('id')
            ->first(['id', 'result', 'finished_at']);
    }
}
