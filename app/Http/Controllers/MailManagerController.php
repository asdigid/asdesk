<?php

namespace App\Http\Controllers;

use App\Console\WorkerWake;
use App\Http\Requests\StoreMailOperationRequest;
use App\MailmanLists;
use App\Models\AccountOperation;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\MailOperation;
use App\Models\MailResource;
use App\Models\MailServerState;
use App\PanelFeatureSettings;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MailManagerController extends Controller
{
    private function filters(Request $request): array
    {
        $groups = PanelFeatureSettings::emailGroups();
        $tabs = array_merge(...array_column($groups, 'tabs'));
        $filters = $request->validate([
            'tab' => ['nullable', Rule::in(array_keys($tabs))],
            'queue_state' => ['nullable', Rule::in(['active', 'incoming', 'deferred', 'hold', 'maildrop'])],
            'log_queue_id' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9]{5,32}\z/'],
            'log_outcome' => ['nullable', Rule::in(['received', 'sent', 'deferred', 'bounced', 'rejected'])],
            'stat_period' => ['nullable', Rule::in(['1', '6', '24'])],
            'stat_domain' => ['nullable', 'string', 'max:253', 'regex:/\A[a-z0-9.-]+\z/'],
            'q' => ['nullable', 'string', 'max:320'],
            'account' => ['nullable', 'integer', 'min:1'],
            'state' => ['nullable', Rule::in(['active', 'suspended', 'local', 'external', 'review'])],
            'sort' => ['nullable', Rule::in(['name', 'owner', 'status', 'quota_bytes', 'updated_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', Rule::in([10, 20, 50])],
        ]);
        $filters['tab'] = $filters['tab'] ?? $groups['accounts']['default'];

        return $filters;
    }

    private function query(array $filters)
    {
        $kind = match ($filters['tab'] ?? '') {
            'mailboxes', 'sending_limits', 'autoresponders', 'auto_forward' => 'mailbox',
            'aliases' => 'alias',
            'queue' => 'queue',
            default => 'domain',
        };
        $query = MailResource::query()->select('mail_resources.*')->with('account')->leftJoin('hosting_accounts as mail_owner', 'mail_owner.id', '=', 'mail_resources.hosting_account_id')->where('mail_resources.kind', $kind)->where('mail_resources.present', true);
        if (in_array($filters['tab'], ['sending_limits', 'autoresponders', 'auto_forward'], true)) {
            $query->where('mail_resources.managed', true)->where('mail_resources.status', '!=', 'review');
        }
        if (! empty($filters['q'])) {
            $query->whereRaw("LOWER(mail_resources.name) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($filters['q'])).'%']);
        }
        if (! empty($filters['account'])) {
            $query->where('mail_resources.hosting_account_id', $filters['account']);
        }
        $state = $kind === 'queue' ? ($filters['queue_state'] ?? null) : ($filters['state'] ?? null);
        if ($state !== null) {
            $query->where('mail_resources.status', $state);
        }
        $sort = ['name' => 'mail_resources.name', 'owner' => 'mail_owner.username', 'status' => 'mail_resources.status', 'quota_bytes' => 'mail_resources.quota_bytes', 'updated_at' => 'mail_resources.updated_at'][$filters['sort'] ?? 'name'];

        return $query->orderBy($sort, $filters['direction'] ?? 'asc')->orderBy('mail_resources.id');
    }

    private function mailingLists(Request $request, MailmanLists $mailman): array
    {
        $params = $request->validate([
            'list_name' => ['nullable', 'string', 'max:63', 'regex:/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/'],
            'lists_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'members_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'held_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $data = ['domain' => $mailman->domain(), 'configured' => $mailman->configured(), 'name' => $params['list_name'] ?? null];
        if (! $data['configured']) {
            return $data;
        }
        try {
            $data['lists'] = $mailman->lists((int) ($params['lists_page'] ?? 1));
            if ($data['name'] !== null) {
                $path = $mailman->privateList($data['name']);
                $data['members'] = $mailman->collection($path.'/roster/member', (int) ($params['members_page'] ?? 1));
                $data['held'] = $mailman->collection($path.'/held', (int) ($params['held_page'] ?? 1), 10);
            }
        } catch (DomainException $error) {
            $data['error'] = $error->getMessage();
        }

        return $data;
    }

    private function deliveryEvents(?MailServerState $state, array $filters): ?array
    {
        $events = $state?->facts['statistics']['delivery_events'] ?? null;
        if (! is_array($events)) {
            return null;
        }

        return array_values(array_filter($events, static fn (array $event): bool => (! isset($filters['log_queue_id']) || $event['queue_id'] === $filters['log_queue_id'])
            && (! isset($filters['log_outcome']) || $event['outcome'] === $filters['log_outcome'])));
    }

    public function index(Request $request, MailmanLists $mailman): View
    {
        $filters = $this->filters($request);
        $state = MailServerState::query()->find(1);

        $localManagement = $state?->localManagementReady() ?? false;
        $domains = MailResource::query()->where('kind', 'domain')->where('present', true)
            ->where(function ($query) use ($localManagement): void {
                $query->where('managed', true);
                if ($localManagement) {
                    $query->orWhere('details->jkt_local_inventory', true);
                }
            })->orderBy('name')->get(['id', 'name', 'hosting_account_id', 'status']);

        return view('mail-manager-index', ['deliveryEvents' => $filters['tab'] === 'logs' ? $this->deliveryEvents($state, $filters) : null, 'mailingLists' => $filters['tab'] === 'mailing_lists' ? $this->mailingLists($request, $mailman) : null, 'filters' => $filters, 'tab' => $filters['tab'], 'items' => $this->query($filters)->paginate((int) ($filters['per_page'] ?? 20))->withQueryString(), 'server' => $state, 'ready' => $state?->ready() ?? false, 'accounts' => HostingAccount::query()->whereIn('status', ['active', 'ssl_pending'])->orderBy('username')->get(['id', 'username', 'primary_domain']), 'domains' => $domains, 'localManagement' => $localManagement, 'mailSetupContact' => Cache::get('asdesk.mail.certificate_contact', ''), 'delegateMailboxes' => MailResource::query()->where('kind', 'mailbox')->where('managed', true)->where('present', true)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'hosting_account_id'])]);
    }

    public function export(Request $request)
    {
        $filters = $this->filters($request);
        $query = $this->query($filters);
        $owners = HostingAccount::query()->pluck('username', 'id');

        return response()->streamDownload(function () use ($query, $owners): void {
            $out = fopen('php://output', 'wb');
            fputcsv($out, ['Type', 'Name', 'Owner', 'Status', 'Managed', 'Quota bytes', 'Checked'], ',', '"', '');
            foreach ($query->cursor() as $row) {
                $values = [$row->kind, $row->name, $owners[$row->hosting_account_id] ?? '', $row->status, $row->managed ? 'Yes' : 'No', $row->quota_bytes, $row->updated_at?->toIso8601String()];
                fputcsv($out, array_map(fn ($v) => preg_match('/\A\s*[=+@-]/u', (string) $v) ? "'".$v : $v, $values), ',', '"', '');
            }fclose($out);
        }, 'asdig-email-'.now()->utc()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    public function store(StoreMailOperationRequest $request): JsonResponse|RedirectResponse
    {
        $data = $request->validated();
        $action = $data['action'];
        if ($action === 'webmail_install') {
            $provider = $data['webmail_provider'] === 'sogo' ? 'sogo' : 'webmail_lite';
            abort_unless(PanelFeatureSettings::current()[PanelFeatureSettings::WEBMAIL[$provider]], 404);
        }
        if ($action === 'managed_mail_setup') {
            abort_unless(gethostname() === 'jkt.asdesk.web.id', 404);

            $operation = $this->queueManagedMailSetup($request->user()->id, $data['certificate_email']);

            return $request->expectsJson()
                ? response()->json(['url' => route('admin.email.operations.show', $operation, absolute: false)], 202)
                : to_route('admin.email.operations.show', $operation);
        }
        $operation = DB::transaction(function () use ($data, $action, $request): MailOperation {
            $server = MailServerState::query()->lockForUpdate()->find(1);
            $localManagement = $server?->localManagementReady()
                && in_array($action, ['domain_create', 'mailbox_create'], true);
            if (! in_array($action, ['check', 'managed_mail_setup'], true) && ! $server?->ready() && ! $localManagement) {
                throw ValidationException::withMessages(['action' => 'Mail foundation is missing, stale or not verified. Install it and run Check Server first.']);
            }
            if (MailOperation::query()->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['action' => 'Another mail operation is pending. Wait for its result.']);
            }
            $resource = null;
            $owner = null;
            $payload = [];
            if (! in_array($action, ['check', 'rdns_check', 'webmail_install', 'domain_create', 'mailbox_create', 'alias_create', 'spam_update', 'configuration_update', 'sender_ip_update', 'sending_limit_default', 'mailbox_sending_limit_bulk'], true)) {
                $resource = MailResource::query()->where('present', true)->where('managed', true)->lockForUpdate()->find($data['resource_id'] ?? 0);
                if (! $resource || $resource->status === 'review') {
                    throw ValidationException::withMessages(['resource_id' => 'Select a verified managed mail resource.']);
                }
                $expected = str_starts_with($action, 'queue_') ? 'queue' : (str_starts_with($action, 'mailbox_') ? 'mailbox' : (str_starts_with($action, 'alias_') ? 'alias' : 'domain'));
                if ($resource->kind !== $expected) {
                    throw ValidationException::withMessages(['resource_id' => 'This action is not valid for the selected resource.']);
                }
                $owner = $resource->hosting_account_id;
                $payload = ['name' => $resource->name, 'revision' => $resource->details['revision'] ?? ''];
            }
            if (in_array($action, ['configuration_update', 'sender_ip_update', 'mailbox_explore'], true)) {
                $expected = $action === 'mailbox_explore' ? 'INSPECT' : 'APPLY';
                if (($data['confirmation'] ?? null) !== $expected) {
                    throw ValidationException::withMessages(['confirmation' => 'Type '.$expected.' to confirm.']);
                }
                if ($action === 'mailbox_explore') {
                    if ($resource->status !== 'active') {
                        throw ValidationException::withMessages(['resource_id' => 'Select an active managed mailbox.']);
                    }
                    $payload += ['folder' => $data['search_folder'], 'days' => (int) $data['search_days'],
                        'sender' => $data['search_sender'] ?? '', 'recipient' => $data['search_recipient'] ?? '',
                        'subject' => $data['search_subject'] ?? '', 'confirmation' => $expected];
                } else {
                    if (($server->facts['configuration_revision'] ?? null) !== $data['configuration_revision']) {
                        throw ValidationException::withMessages(['configuration_revision' => 'Configuration changed. Run Check Server and review the settings again.']);
                    }
                    $payload = ['revision' => $data['configuration_revision'], 'confirmation' => $expected];
                    $payload += $action === 'configuration_update'
                        ? ['message_size_mb' => (int) $data['message_size_mb'], 'imap_connection_limit' => (int) $data['imap_connection_limit']]
                        : ['ipv4' => $data['smtp_ipv4'] ?? '', 'ipv6' => $data['smtp_ipv6'] ?? ''];
                    if ($action === 'configuration_update' && isset($data['forward_recipient_limit'])) {
                        $limit = (int) $data['forward_recipient_limit'];
                        $mailbox = MailResource::query()->where('kind', 'mailbox')
                            ->where('managed', true)->where('present', true)->select(['name', 'details'])
                            ->cursor()->first(fn (MailResource $mailbox): bool => count((array) ($mailbox->details['auto_forward'] ?? [])) > $limit);
                        if ($mailbox) {
                            throw ValidationException::withMessages(['forward_recipient_limit' => "Update the forwarding rule for {$mailbox->name} before lowering the limit."]);
                        }
                        $payload['forward_recipient_limit'] = $limit;
                    }
                }
            }

            if ($action === 'mailbox_auto_forward') {
                $enabled = (bool) $data['forward_enabled'];
                $destinations = $enabled
                    ? array_map('strtolower', $data['forward_destinations'] ?? (isset($data['destination']) ? [$data['destination']] : []))
                    : [];
                if ($enabled && $resource->status !== 'active') {
                    throw ValidationException::withMessages(['resource_id' => 'Enable the mailbox before setting up forwarding.']);
                }
                if ($enabled && ($destinations === [] || in_array(strtolower($resource->name), $destinations, true))) {
                    throw ValidationException::withMessages(['forward_destinations' => 'Enter at least one destination and exclude the source mailbox.']);
                }
                $recipientLimit = $server->forwardRecipientLimit();
                if (count($destinations) > $recipientLimit) {
                    $message = $recipientLimit === 0
                        ? 'Automatic forwarding is disabled by the mail server configuration.'
                        : "Use at most {$recipientLimit} forwarding addresses.";
                    throw ValidationException::withMessages(['forward_destinations' => $message]);
                }
                $payload += [
                    'enabled' => $enabled,
                    'destinations' => $destinations,
                    'keep_copy' => (bool) ($data['forward_keep_copy'] ?? true),
                ];
            }

            if ($action === 'mailbox_autoresponder') {
                $enabled = (bool) $data['vacation_enabled'];
                if ($enabled && $resource->status !== 'active') {
                    throw ValidationException::withMessages(['resource_id' => 'Enable the mailbox before setting an autoresponder.']);
                }
                if ($enabled && (blank($data['vacation_subject'] ?? null) || blank($data['vacation_message'] ?? null))) {
                    throw ValidationException::withMessages(['vacation_message' => 'Enter a subject and reply message before enabling the autoresponder.']);
                }
                $start = $enabled ? ($data['vacation_start'] ?? null) : null;
                $end = $enabled ? ($data['vacation_end'] ?? null) : null;
                if ($start !== null && $end !== null && $end <= $start) {
                    throw ValidationException::withMessages(['vacation_end' => 'End time must be after start time.']);
                }
                $payload += ['enabled' => $enabled, 'subject' => $enabled ? $data['vacation_subject'] : '',
                    'message' => $enabled ? $data['vacation_message'] : '', 'start' => $start, 'end' => $end];
            }
            if ($action === 'sending_limit_default') {
                $payload = ['recipient_limit' => (int) $data['recipient_limit']];
            }
            if ($action === 'mailbox_sending_limit_bulk') {
                $ids = $data['resource_ids'];
                $mailboxes = MailResource::query()->whereKey($ids)->where('kind', 'mailbox')
                    ->where('present', true)->where('managed', true)->where('status', '!=', 'review')
                    ->orderBy('id')->lockForUpdate()->get();
                if ($mailboxes->count() !== count($ids) || $mailboxes->contains(fn (MailResource $mailbox) => ! $mailbox->hosting_account_id)) {
                    throw ValidationException::withMessages(['resource_ids' => 'Select verified managed mailboxes and try again.']);
                }
                $payload['mailboxes'] = $mailboxes->map(fn (MailResource $mailbox) => [
                    'name' => $mailbox->name,
                    'owner' => (int) $mailbox->hosting_account_id,
                    'revision' => $mailbox->details['revision'] ?? '',
                ])->all();
            }
            if (in_array($action, ['mailbox_sending_limit', 'mailbox_sending_limit_bulk'], true)) {
                $mode = $data['limit_mode'];
                $limit = $mode === 'custom' ? (int) $data['recipient_limit'] : null;
                if ($mode === 'custom' && $limit < 1) {
                    throw ValidationException::withMessages(['recipient_limit' => 'Enter at least 1 recipient for a custom limit.']);
                }
                $payload += ['limit_mode' => $mode, 'recipient_limit' => $limit];
            }
            if ($action === 'webmail_install') {
                if (($data['confirmation'] ?? '') !== 'INSTALL') {
                    throw ValidationException::withMessages(['confirmation' => 'Type INSTALL to confirm webmail installation.']);
                }
                $provider = $data['webmail_provider'];
                $fact = $provider === 'sogo' ? 'sogo' : 'webmail_lite';
                if (in_array($server->facts[$fact] ?? '', ['ready', 'configured'], true)) {
                    throw ValidationException::withMessages(['webmail_provider' => 'This webmail is already configured. Open it or review its existing installation.']);
                }
                $payload = ['provider' => $provider, 'hostname' => $data['webmail_hostname'], 'certificate_email' => $data['certificate_email'], 'confirmation' => 'INSTALL'];
            }
            if (in_array($action, ['domain_create', 'mailbox_create', 'alias_create'], true)) {
                $owner = $data['hosting_account_id'] ?? null;
            }
            if ($owner) {
                $account = HostingAccount::query()->lockForUpdate()->find($owner);
                if (! $account || ! in_array($account->status, ['active', 'ssl_pending'], true) || AccountOperation::query()->where('hosting_account_id', $owner)->whereIn('status', ['queued', 'running'])->exists()) {
                    throw ValidationException::withMessages(['hosting_account_id' => 'Select an active owner with no account operation pending.']);
                }
            }
            if (in_array($action, ['mailbox_delegate_update', 'mailbox_delegate_revoke'], true)) {
                $delegate = MailResource::query()->where('kind', 'mailbox')->where('managed', true)->where('present', true)->where('status', 'active')->where('hosting_account_id', $owner)->lockForUpdate()->find($data['delegate_id']);
                if ($resource->status !== 'active' || ! $delegate || $delegate->id === $resource->id) {
                    throw ValidationException::withMessages(['delegate_id' => 'Select another active managed mailbox belonging to the same hosting account.']);
                }
                if (($resource->details['delegation_revision'] ?? '') !== $data['delegation_revision']) {
                    throw ValidationException::withMessages(['delegation_revision' => 'Delegates changed or have not been checked. Run Check Server and reopen this mailbox.']);
                }
                $revoking = $action === 'mailbox_delegate_revoke';
                $confirmation = $revoking ? 'REVOKE' : 'GRANT';
                if (($data['confirmation'] ?? '') !== $confirmation) {
                    throw ValidationException::withMessages(['confirmation' => 'Type '.$confirmation.' to confirm the delegation change.']);
                }
                $existing = collect($resource->details['delegates'] ?? [])->firstWhere('delegate', $delegate->name);
                if ($revoking && ! $existing) {
                    throw ValidationException::withMessages(['delegate_id' => 'Only panel-managed delegates can be revoked here. External grants require administrator review.']);
                }
                $payload += ['delegate' => $delegate->name, 'delegation_revision' => $data['delegation_revision'], 'confirmation' => $confirmation];
                if (! $revoking) {
                    $folders = array_values($data['folders'] ?? []);
                    $sendAs = (bool) ($data['send_as'] ?? false);
                    if (! $folders && ! $sendAs) {
                        throw ValidationException::withMessages(['folders' => 'Select a shared folder or send-as permission.']);
                    }
                    $payload += ['folders' => $folders, 'access' => $data['access'], 'send_as' => $sendAs];
                }
            }
            if ($action === 'domain_create') {
                $domain = $data['domain'] ?? '';
                $owned = HostingAccount::query()->where('id', $owner)->where('primary_domain', $domain)->exists() || HostingDomain::query()->where('hosting_account_id', $owner)->where('name', $domain)->whereIn('status', ['active', 'ssl_pending'])->exists();
                if (! $owner || ! $owned) {
                    throw ValidationException::withMessages(['domain' => 'Select an active website domain owned by this account.']);
                }
                if (MailResource::query()->where('kind', 'domain')->where('name', $domain)->where('present', true)->exists()) {
                    throw ValidationException::withMessages(['domain' => 'This mail domain already exists.']);
                }
                $payload = ['name' => $domain, 'routing' => $data['routing'] ?? 'external'];
            }
            if (in_array($action, ['domain_create', 'domain_route'], true)) {
                $payload['routing'] = $data['routing'] ?? 'external';
                if ($payload['routing'] === 'local' && ($data['confirmation'] ?? '') !== 'LOCAL') {
                    throw ValidationException::withMessages(['confirmation' => 'Type LOCAL to enable local mail routing. Existing external routing and MX records are not changed automatically.']);
                }
            }
            if (in_array($action, ['mailbox_create', 'alias_create'], true)) {
                $domain = MailResource::query()->where('kind', 'domain')->where('name', $data['domain'] ?? '')
                    ->where('hosting_account_id', $owner)->where('present', true)->where('status', 'local')
                    ->when($localManagement,
                        fn ($query) => $query->where('details->jkt_local_inventory', true),
                        fn ($query) => $query->where('managed', true))
                    ->first();
                if (! $domain || empty($data['local_part'])) {
                    throw ValidationException::withMessages(['domain' => 'Select a local mail domain owned by this account and supply a local part.']);
                }
                $payload = ['name' => $data['local_part'].'@'.$domain->name, 'domain' => $domain->name, 'local_part' => $data['local_part']];
                if (MailResource::query()->whereIn('kind', ['mailbox', 'alias'])->where('name', $payload['name'])->where('present', true)->exists()) {
                    throw ValidationException::withMessages(['local_part' => 'That mailbox or alias already exists.']);
                }
            }
            if (in_array($action, ['mailbox_create', 'mailbox_password'], true)) {
                if (! defined('CRYPT_SHA512') || ! CRYPT_SHA512) {
                    throw ValidationException::withMessages(['password' => 'SHA512-CRYPT support is required on the panel PHP runtime.']);
                }
                $salt = substr(strtr(base64_encode(random_bytes(16)), '+', '.'), 0, 16);
                $hash = crypt($data['password'], '$6$rounds=100000$'.$salt.'$');
                if (! str_starts_with($hash, '$6$')) {
                    throw ValidationException::withMessages(['password' => 'Mailbox password hashing failed.']);
                }
                $payload['password_hash'] = $hash;
            }
            if (in_array($action, ['mailbox_create', 'mailbox_quota'], true)) {
                if (empty($data['quota_mb'])) {
                    throw ValidationException::withMessages(['quota_mb' => 'Supply a positive mailbox quota in MB.']);
                }
                $payload['quota_mb'] = (int) $data['quota_mb'];
            }
            if (in_array($action, ['alias_create', 'alias_update'], true)) {
                $destination = strtolower($data['destination'] ?? '');
                if (! $destination || $destination === $payload['name']) {
                    throw ValidationException::withMessages(['destination' => 'Supply one different destination email address.']);
                }
                $payload['destination'] = $destination;
            }
            if (str_ends_with($action, '_delete') && ($data['confirmation'] ?? '') !== 'DELETE') {
                throw ValidationException::withMessages(['confirmation' => 'Type DELETE to confirm deletion.']);
            }
            if ($action === 'spam_update') {
                $reject = (int) ($data['reject_score'] ?? 15);
                $header = (int) ($data['header_score'] ?? 6);
                if ($header >= $reject) {
                    throw ValidationException::withMessages(['header_score' => 'Header score must be lower than rejection score.']);
                }
                $lists = [];
                foreach (['allowlist', 'blocklist'] as $key) {
                    $entries = array_values(array_unique(array_filter(array_map(fn ($line) => strtolower(trim($line)), preg_split('/\R/', $data[$key] ?? '')))));
                    if (count($entries) > 100) {
                        throw ValidationException::withMessages([$key => 'Use at most 100 entries per list.']);
                    }
                    foreach ($entries as $entry) {
                        $pattern = str_contains($entry, '@') ? '/\A[a-z0-9](?:[a-z0-9._+\-]{0,62}[a-z0-9])?@(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/' : '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/';
                        if (strlen($entry) > 254 || str_contains($entry, '..') || ! preg_match($pattern, $entry)) {
                            throw ValidationException::withMessages([$key => 'Use simple ASCII email addresses or domains, one per line.']);
                        }
                    }
                    $lists[$key] = $entries;
                }
                if (array_intersect($lists['allowlist'], $lists['blocklist'])) {
                    throw ValidationException::withMessages(['blocklist' => 'A sender cannot appear on both lists.']);
                }
                $payload = ['reject_score' => $reject, 'header_score' => $header, 'allowlist' => $data['allowlist'] ?? '', 'blocklist' => $data['blocklist'] ?? ''];
            }
            if (str_ends_with($action, '_delete') || in_array($action, ['domain_create', 'domain_route'], true)) {
                $payload['confirmation'] = $data['confirmation'] ?? '';
            }

            return MailOperation::query()->create(['hosting_account_id' => $owner, 'requested_by' => $request->user()->id, 'action' => $action, 'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for the root mail worker.', 'payload' => $payload]);
        });

        if (in_array($action, ['sending_limit_default', 'mailbox_sending_limit', 'mailbox_sending_limit_bulk'], true) && ! $request->expectsJson()) {
            return redirect()->route('admin.email.operations.show', $operation);
        }

        if (in_array($action, ['mailbox_autoresponder', 'mailbox_auto_forward', 'configuration_update', 'sender_ip_update', 'mailbox_explore'], true) && ! $request->expectsJson()) {
            return redirect()->route('admin.email.operations.show', $operation);
        }

        return response()->json(['url' => route('admin.email.operations.show', $operation, absolute: false)], 202);
    }

    public function queueManagedMailSetup(int $administratorId, string $contact, bool $firstRun = false): ?MailOperation
    {
        Cache::forever('asdesk.mail.certificate_contact', $contact);

        $operation = DB::transaction(function () use ($administratorId, $contact, $firstRun): ?MailOperation {
            $server = MailServerState::query()->lockForUpdate()->find(1);
            $operations = MailOperation::query()->whereIn('status', ['queued', 'running']);

            if ($firstRun && ($server?->verified || (clone $operations)->where('action', 'managed_mail_setup')->exists())) {
                return null;
            }

            if (! $firstRun && $operations->exists()) {
                throw ValidationException::withMessages(['action' => 'Another mail operation is pending. Wait for its result.']);
            }

            return MailOperation::query()->create([
                'requested_by' => $administratorId,
                'action' => 'managed_mail_setup',
                'status' => 'queued',
                'stage' => 'queued',
                'message' => 'Waiting for the root mail worker.',
                'payload' => ['certificate_email' => $contact],
            ]);
        });

        if ($operation !== null) {
            WorkerWake::notify('mail');
        }

        return $operation;
    }

    public function operation(MailOperation $mailOperation): View|Response
    {
        if ($mailOperation->action === 'mailbox_explore') {
            abort_unless((int) auth()->id() === $mailOperation->requested_by, 404);

            return response()->view('mail-operation', ['operation' => $mailOperation])
                ->header('Cache-Control', 'no-store, private');
        }

        return view('mail-operation', ['operation' => $mailOperation]);
    }

    public function progress(MailOperation $mailOperation): JsonResponse
    {
        abort_if($mailOperation->action === 'mailbox_explore' && (int) auth()->id() !== $mailOperation->requested_by, 404);

        return response()->json(array_merge($mailOperation->only(['id', 'action', 'status', 'stage', 'message', 'created_at', 'finished_at']), ['server_now' => now()->getTimestamp()]))->header('Cache-Control', 'no-store, private');
    }
}
