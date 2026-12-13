<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DnsIntegrationController extends Controller
{
    private const RECORD_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    private const HOSTNAME = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    public function external(Request $request): View
    {
        $zone = $this->cloudflareZone();
        $page = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:10000']])['page'] ?? 1;
        $records = [];
        $error = null;
        $pages = 1;

        if ($zone) {
            try {
                $response = $this->cloudflare('GET', 'dns_records', ['page' => $page, 'per_page' => 50]);
                $records = $response['result'];
                $pages = (int) ($response['result_info']['total_pages'] ?? 1);
            } catch (ValidationException $exception) {
                $error = $exception->errors()['provider'][0];
            }
        }

        return view('dns-external-records', [
            'zone' => $zone,
            'records' => $records,
            'page' => (int) $page,
            'pages' => $pages,
            'error' => $error,
            'types' => self::RECORD_TYPES,
        ]);
    }

    public function publish(Request $request): RedirectResponse
    {
        $zone = $this->cloudflareZone();
        abort_unless($zone, 404);

        $data = $request->validate([
            'operation' => ['required', Rule::in(['create', 'update', 'delete'])],
            'record_id' => ['exclude_if:operation,create', 'required', 'regex:/\A[a-f0-9]{32}\z/'],
            'type' => ['exclude_if:operation,delete', 'required', Rule::in(self::RECORD_TYPES)],
            'name' => ['exclude_if:operation,delete', 'required', 'string', 'max:253', 'regex:/\A(?:\*\.)?[a-zA-Z0-9_][a-zA-Z0-9_.-]*\z/'],
            'content' => ['exclude_if:operation,delete', 'required', 'string', 'max:4096'],
            'ttl' => ['exclude_if:operation,delete', 'required', 'integer', 'min:1', 'max:86400'],
            'priority' => ['exclude_if:operation,delete', 'required_if:type,MX', 'nullable', 'integer', 'min:0', 'max:65535'],
            'confirmation' => ['required', Rule::in($request->input('operation') === 'delete' ? ['DELETE'] : ['PUBLISH'])],
        ]);

        $path = 'dns_records';
        if (isset($data['record_id'])) {
            $path .= '/'.$data['record_id'];
            $existing = $this->cloudflare('GET', $path)['result'];
            $existingName = strtolower(rtrim((string) ($existing['name'] ?? ''), '.'));
            if (($existingName !== $zone && ! str_ends_with($existingName, '.'.$zone))
                || ! in_array($existing['type'] ?? null, self::RECORD_TYPES, true)
                || ! empty($existing['meta']['managed_by_apps']) || ! empty($existing['meta']['managed_by_argo_tunnel'])) {
                throw ValidationException::withMessages(['provider' => 'This record is outside the supported record set.']);
            }
        }

        if ($data['operation'] === 'delete') {
            $this->cloudflare('DELETE', $path);
        } else {
            $name = strtolower(rtrim($data['name'], '.'));
            if ($name !== $zone && ! str_ends_with($name, '.'.$zone)) {
                throw ValidationException::withMessages(['name' => 'Enter a full record name inside '.$zone.'.']);
            }
            $content = $data['content'];
            $valid = match ($data['type']) {
                'A' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
                'AAAA' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
                'CNAME', 'MX' => preg_match(self::HOSTNAME, strtolower(rtrim($content, '.'))) === 1,
                'TXT' => ! preg_match('/[\x00-\x1f\x7f]/', $content),
            };
            if (! $valid || ((int) $data['ttl'] !== 1 && (int) $data['ttl'] < 60)) {
                throw ValidationException::withMessages(['provider' => 'Enter valid record content and a TTL of 1 (automatic) or at least 60 seconds.']);
            }
            if (isset($existing) && $existing['type'] !== $data['type']) {
                throw ValidationException::withMessages(['type' => 'An existing record must keep its current type.']);
            }

            $record = ['type' => $data['type'], 'name' => $name, 'content' => $content, 'ttl' => (int) $data['ttl']];
            if ($data['type'] === 'MX') {
                $record['priority'] = (int) $data['priority'];
            }
            $this->cloudflare($data['operation'] === 'create' ? 'POST' : 'PATCH', $path, $record);
        }

        return to_route('admin.dns.zones.external')->with('status', 'Cloudflare accepted the DNS change.');
    }

    public function glue(Request $request): RedirectResponse
    {
        $settings = config('services.namecheap_glue');
        abort_unless($settings['user'] && $settings['key'] && $settings['client_ip'] && $settings['sld'] && $settings['tld'], 404);

        $data = $request->validate([
            'operation' => ['required', Rule::in(['check', 'create', 'update'])],
            'nameserver' => ['required', 'string', 'max:150', 'regex:'.self::HOSTNAME],
            'ipv4' => ['exclude_if:operation,check', 'required', 'ipv4'],
            'old_ipv4' => ['exclude_unless:operation,update', 'required', 'ipv4'],
            'confirmation' => ['exclude_if:operation,check', 'required', 'in:PUBLISH'],
        ]);

        $domain = strtolower($settings['sld'].'.'.$settings['tld']);
        if (! str_ends_with($data['nameserver'], '.'.$domain)) {
            throw ValidationException::withMessages(['nameserver' => 'Use a nameserver under '.$domain.'.']);
        }
        if (isset($data['ipv4']) && (! filter_var($data['ipv4'], FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
            || (int) explode('.', $data['ipv4'], 2)[0] >= 224)) {
            throw ValidationException::withMessages(['ipv4' => 'Enter a public IPv4 address.']);
        }

        $method = $data['operation'] === 'check' ? 'getInfo' : $data['operation'];
        $parameters = [
            'ApiUser' => $settings['user'],
            'ApiKey' => $settings['key'],
            'UserName' => $settings['user'],
            'ClientIp' => $settings['client_ip'],
            'Command' => 'namecheap.domains.ns.'.$method,
            'SLD' => $settings['sld'],
            'TLD' => $settings['tld'],
            'Nameserver' => $data['nameserver'],
        ];
        if (isset($data['ipv4'])) {
            $parameters['IP'] = $data['ipv4'];
        }
        if (isset($data['old_ipv4'])) {
            $parameters['OldIP'] = $data['old_ipv4'];
        }

        try {
            $response = $this->http()->get('https://api.namecheap.com/xml.response', $parameters);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['provider' => 'Namecheap did not return a response. Check the registered address before retrying.']);
        }

        $xml = $response->successful() && strlen($response->body()) <= 131072
            && ! preg_match('/<!DOCTYPE/i', $response->body())
            ? @simplexml_load_string($response->body(), options: LIBXML_NONET)
            : false;
        $resultName = match ($method) {
            'getInfo' => 'DomainNSInfoResult',
            'create' => 'DomainNSCreateResult',
            'update' => 'DomainNSUpdateResult',
        };
        $result = $xml ? $xml->CommandResponse->{$resultName} : null;
        if (! $xml || (string) $xml['Status'] !== 'OK' || ! $result
            || ($method !== 'getInfo' && (string) $result['IsSuccess'] !== 'true')) {
            throw ValidationException::withMessages(['provider' => 'Namecheap did not confirm the request. Check API access and the registered nameserver.']);
        }

        $message = $method === 'getInfo'
            ? $data['nameserver'].' is registered at '.(string) $result['IP'].'.'
            : 'Namecheap accepted the glue change. Check the parent referral after it propagates.';

        return to_route('admin.dns.zones.nameservers')->with('status', $message);
    }

    private function cloudflareZone(): ?string
    {
        $settings = config('services.cloudflare_dns');
        $zone = strtolower((string) $settings['zone']);
        if (! $settings['token'] || ! preg_match('/\A[a-f0-9]{32}\z/', (string) $settings['zone_id']) || ! preg_match(self::HOSTNAME, $zone)) {
            return null;
        }

        return $zone;
    }

    private function cloudflare(string $method, string $path, array $parameters = []): array
    {
        $settings = config('services.cloudflare_dns');
        try {
            $response = $this->http()->acceptJson()->withToken($settings['token'])->send(
                $method,
                'https://api.cloudflare.com/client/v4/zones/'.$settings['zone_id'].'/'.$path,
                [$method === 'GET' ? 'query' : 'json' => $parameters],
            );
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['provider' => 'Cloudflare did not return a response. Refresh the record list before retrying a change.']);
        }

        $data = $response->json();
        if (! $response->successful() || ($data['success'] ?? false) !== true || ! is_array($data['result'] ?? null)) {
            throw ValidationException::withMessages(['provider' => 'Cloudflare did not confirm the request. Check the zone, token permissions, and record values.']);
        }

        return $data;
    }

    private function http(): PendingRequest
    {
        return Http::connectTimeout(3)->timeout(8)->withoutRedirecting();
    }
}
