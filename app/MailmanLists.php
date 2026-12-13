<?php

namespace App;

use App\Models\MailResource;
use DomainException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class MailmanLists
{
    private const POLICY = [
        'advertised' => false,
        'archive_policy' => 'never',
        'member_roster_visibility' => 'moderators',
        'subscription_policy' => 'confirm_then_moderate',
        'unsubscription_policy' => 'confirm',
        'default_member_action' => 'hold',
        'default_nonmember_action' => 'hold',
        'emergency' => true,
        'max_message_size' => 256,
    ];

    public function domain(): ?string
    {
        $domain = config('mailman.domain');
        if (! is_string($domain) || ! preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $domain)) {
            return null;
        }

        return $domain;
    }

    public function configured(): bool
    {
        return $this->domain() !== null && filled(config('mailman.username'))
            && filled(config('mailman.password')) && config('mailman.password') !== 'restpass';
    }

    public function collection(string $path, int $page, int $count = 20): array
    {
        $data = $this->request('GET', $path, compact('page', 'count'))->json();

        return ['entries' => $data['entries'] ?? [], 'more' => ($data['total_size'] ?? 0) > $page * $count];
    }

    public function lists(int $page): array
    {
        return $this->collection('domains/'.$this->domain().'/lists', $page);
    }

    public function listPath(string $name): string
    {
        if (! preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $name)) {
            throw new DomainException('Enter a valid list name.');
        }

        return 'lists/'.rawurlencode($name.'@'.$this->domain());
    }

    public function privateList(string $name): string
    {
        $path = $this->listPath($name);
        $policy = $this->request('GET', $path.'/config')->json();
        foreach (self::POLICY as $key => $value) {
            if (($policy[$key] ?? null) !== $value) {
                throw new DomainException('This list differs from the ASDesk private moderation policy. Review its Mailman configuration.');
            }
        }

        return $path;
    }

    public function create(string $name): void
    {
        $path = $this->listPath($name);
        $this->request('POST', 'lists', ['fqdn_listname' => $name.'@'.$this->domain(), 'style_name' => 'private-default']);
        try {
            $this->request('PATCH', $path.'/config', self::POLICY);
            $this->privateList($name);
        } catch (DomainException $error) {
            try {
                $this->request('DELETE', $path);
            } catch (DomainException) {
                throw new DomainException('List setup could not be verified or rolled back. Review the new list in Mailman before using it.');
            }

            throw $error;
        }
    }

    public function invite(string $name, string $email): void
    {
        $this->privateList($name);
        if (str_ends_with(strtolower($email), '@'.$this->domain())) {
            throw new DomainException('List-domain addresses cannot be invited as members.');
        }
        $this->request('POST', 'members', ['list_id' => $name.'.'.$this->domain(), 'subscriber' => $email, 'invitation' => true]);
    }

    public function remove(string $name, int $member): void
    {
        $this->privateList($name);
        $record = $this->request('GET', 'members/'.$member)->json();
        if (($record['list_id'] ?? null) !== $name.'.'.$this->domain() || ($record['role'] ?? null) !== 'member') {
            throw new DomainException('This subscription does not belong to the selected list.');
        }
        $this->request('DELETE', 'members/'.$member);
    }

    public function moderate(string $name, int $post, string $action): void
    {
        if (! in_array($action, ['accept', 'discard'], true)) {
            throw new DomainException('Choose a moderation action.');
        }
        $path = $this->privateList($name);
        $this->request('POST', $path.'/held/'.$post, ['action' => $action]);
    }

    private function request(string $method, string $path, array $data = []): Response
    {
        if (! $this->configured()) {
            throw new DomainException('Mailman is awaiting setup.');
        }
        if (MailResource::query()->where('kind', 'domain')->where('present', true)->where('name', $this->domain())->exists()) {
            throw new DomainException('Use a dedicated list subdomain outside the managed mail domains.');
        }

        try {
            $options = $method === 'GET' ? ['query' => $data] : ['form_params' => array_map(
                fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : $value,
                $data,
            )];
            $response = Http::withBasicAuth(config('mailman.username'), config('mailman.password'))
                ->asForm()->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->withOptions(['proxy' => ''])->send($method, 'http://127.0.0.1:8001/3.1/'.$path, $options);
        } catch (Throwable) {
            throw new DomainException('Mailman could not be reached on the local REST endpoint.');
        }

        if (! $response->successful()) {
            throw new DomainException(match ($response->status()) {
                401, 403 => 'Mailman REST credentials were rejected.',
                404 => 'The Mailman domain, list, or item could not be found.',
                409 => 'The list or subscription already exists or changed. Refresh and review it.',
                default => 'Mailman declined the request. Review its service log.',
            });
        }

        return $response;
    }
}
