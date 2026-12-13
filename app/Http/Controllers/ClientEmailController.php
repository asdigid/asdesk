<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreClientMailOperationRequest;
use App\MailmanLists;
use App\Models\HostingAccount;
use App\Models\HostingDomain;
use App\Models\MailOperation;
use App\Models\MailResource;
use App\Models\MailServerState;
use App\PanelFeatureSettings;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientEmailController extends Controller
{
    private function authorizeClient(Request $request): void
    {
        abort_unless($request->user() && ! $request->user()->is_admin && $request->user()->canAccessWorkspace('client'), 403);
    }

    private function ownedAccount(Request $request, int $id): HostingAccount
    {
        $this->authorizeClient($request);

        return $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->findOrFail($id);
    }

    private function groups(): array
    {
        return array_intersect_key(PanelFeatureSettings::emailGroups(), array_flip(['accounts', 'protection', 'activity']));
    }

    private function listDomainOwned(HostingAccount $account, MailmanLists $lists): bool
    {
        return $lists->configured() && MailResource::query()->where('hosting_account_id', $account->id)->where('kind', 'domain')->where('name', $lists->domain())->where('present', true)->where('managed', true)->where('status', 'local')->exists();
    }

    public function index(Request $request, MailmanLists $mailman): Response|JsonResponse
    {
        $this->authorizeClient($request);
        $groups = $this->groups();
        $filters = $request->validate([
            'group' => ['nullable', Rule::in(array_keys($groups))],
            'tab' => ['nullable', 'string', 'max:30'],
            'account' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:120'],
            'queue_id' => ['nullable', 'string', 'max:120', 'regex:/\A[A-Za-z0-9]*\z/'],
            'status' => ['nullable', 'string', 'max:32', 'regex:/\A[a-z_]+\z/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', Rule::in([10, 20, 50])],
            'period' => ['nullable', Rule::in(['1', '6', '24'])],
            'lists_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'members_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'held_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'list_name' => ['nullable', 'regex:/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/'],
        ]);
        $group = $filters['group'] ?? 'accounts';
        $tab = $filters['tab'] ?? $groups[$group]['default'];
        abort_unless(isset($groups[$group]['tabs'][$tab]), 404);
        $accounts = $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->orderBy('username')->get();
        $account = isset($filters['account']) ? $this->ownedAccount($request, (int) $filters['account']) : $accounts->first();
        $resources = $account ? MailResource::query()->where('hosting_account_id', $account->id)->where('present', true)->whereIn('kind', ['domain', 'mailbox', 'alias'])->orderBy('name')->get() : collect();
        $mailDomains = $resources->where('kind', 'domain')->where('managed', true);
        $mailboxes = $resources->where('kind', 'mailbox')->where('managed', true)->where('status', '!=', 'review');
        $webDomains = $account ? collect([$account->primary_domain])->merge(HostingDomain::query()->where('hosting_account_id', $account->id)->whereIn('status', ['active', 'ssl_pending'])->pluck('name'))->unique()->values() : collect();
        $kind = in_array($tab, ['mailboxes', 'auto_forward', 'autoresponders', 'sending_limits', 'explorer'], true) ? 'mailbox' : ($tab === 'aliases' ? 'alias' : 'domain');
        $rows = $resources->where('kind', $kind);
        if (in_array($tab, ['auto_forward', 'autoresponders', 'sending_limits'], true)) {
            $rows = $rows->where('managed', true)->where('status', '!=', 'review');
        }
        $state = MailServerState::query()->find(1);
        $facts = $state?->facts ?? [];
        $checkedAt = $state?->checked_at;
        $ready = $state?->ready() ?? false;
        $forwardLimit = $state?->forwardRecipientLimit();
        $ownedDomains = $mailDomains->pluck('name');
        $events = collect($facts['statistics']['delivery_events'] ?? [])->filter(fn ($row) => is_array($row) && $ownedDomains->contains($row['domain'] ?? null))->map(fn ($row) => array_intersect_key($row, array_flip(['time', 'domain', 'outcome', 'queue_id', 'dsn'])))->values();
        $counts = null;
        $statisticsUnavailable = ($facts['statistics']['status'] ?? '') === 'unavailable';
        $period = (string) ($filters['period'] ?? '24');
        if (($facts['statistics']['status'] ?? '') === 'available') {
            $buckets = $facts['statistics']['periods'][$period]['domains'] ?? [];
            $counts = ['received' => 0, 'sent' => 0, 'deferred' => 0, 'rejected' => 0];
            foreach ($ownedDomains as $domain) {
                foreach (array_keys($counts) as $key) {
                    $counts[$key] += (int) ($buckets[$domain][$key] ?? 0);
                }
            }
        }
        if ($tab === 'logs') {
            $rows = $events;
        }
        if ($tab === 'queue') {
            $rows = MailResource::query()->where('kind', 'queue')->where('present', true)->get()->filter(function ($row) use ($ownedDomains): bool {
                $recipients = $row->details['recipients'] ?? [];

                return is_array($recipients) && count($recipients) > 0 && collect($recipients)->every(fn ($address) => is_string($address) && $ownedDomains->contains(strtolower(substr(strrchr($address, '@') ?: '', 1))));
            })->map(fn ($row) => ['name' => $row->name, 'status' => $row->status, 'recipients' => $row->details['recipients'], 'size' => $row->details['size'] ?? null, 'arrival' => $row->details['arrival'] ?? null, 'sender' => $row->details['sender'] ?? '']);
        }
        $webmailLinks = [];
        $webmailStatuses = [];
        $features = PanelFeatureSettings::current();
        foreach (['sogo' => 'SOGo', 'webmail_lite' => 'WebMail Lite', 'snappymail' => 'SnappyMail'] as $provider => $label) {
            if (! $features[PanelFeatureSettings::WEBMAIL[$provider]]) {
                continue;
            }
            $url = $facts[$provider.'_url'] ?? '';
            if (preg_match('~\Ahttps://[a-z0-9.-]+/(?:SOGo/)?\z~', $url)) {
                $webmailLinks[$label] = $url;
            }
            $status = $facts[$provider] ?? 'Not configured';
            $webmailStatuses[$label] = $status === 'configured' ? 'Ready' : ucfirst($status);
        }
        $policy = json_decode(@file_get_contents('/etc/asdesk-sending-limits.json') ?: '{}', true);
        $overrides = json_decode(@file_get_contents('/etc/asdesk-sending-limits-mailboxes.json') ?: '{}', true);
        $sendingLimits = $mailboxes->mapWithKeys(function ($mailbox) use ($policy, $overrides): array {
            $value = is_array($overrides) && array_key_exists($mailbox->name, $overrides) ? $overrides[$mailbox->name] : ($policy['recipients_per_hour'] ?? null);

            return [$mailbox->name => is_int($value) && $value >= 0 ? $value : null];
        });
        $sendingPolicies = $mailboxes->mapWithKeys(function ($mailbox) use ($overrides): array {
            $override = is_array($overrides) ? ($overrides[$mailbox->name] ?? null) : null;

            return [$mailbox->name => is_int($override) && $override >= 0 ? ($override === 0 ? 'Unlimited' : 'Custom limit') : 'Global default'];
        });
        $spamPolicy = array_intersect_key($facts['spam'] ?? [], array_flip(['header_score', 'reject_score']));
        $rdns = array_intersect_key(is_array($facts['rdns'] ?? null) ? $facts['rdns'] : [], array_flip(['hostname', 'server_ip', 'ptr', 'forward_matches', 'ptr_matches', 'helo', 'checked_at']));
        $lists = ['available' => $tab === 'mailing_lists' && $account && $this->listDomainOwned($account, $mailman), 'name' => $filters['list_name'] ?? null];
        if ($tab === 'mailing_lists' && $lists['available']) {
            try {
                $listing = $mailman->lists((int) ($filters['lists_page'] ?? 1));
                $lists['entries'] = $listing['entries'];
                $lists['lists_more'] = $listing['more'];
                if ($lists['name']) {
                    $path = $mailman->privateList($lists['name']);
                    $members = $mailman->collection($path.'/roster/member', (int) ($filters['members_page'] ?? 1));
                    $held = $mailman->collection($path.'/held', (int) ($filters['held_page'] ?? 1), 10);
                    $lists['members'] = $members['entries'];
                    $lists['members_more'] = $members['more'];
                    $lists['held'] = $held['entries'];
                    $lists['held_more'] = $held['more'];
                }
            } catch (DomainException $error) {
                $lists['error'] = 'Mailing-list service is unavailable or requires administrator review.';
            }
        }
        $activity = in_array($tab, ['logs', 'queue'], true);
        $search = mb_strtolower($activity ? ($filters['queue_id'] ?? '') : ($filters['q'] ?? ''));
        $activitySnapshot = $tab === 'logs' ? array_key_exists('delivery_events', $facts['statistics'] ?? []) : $checkedAt !== null;
        $activityOptions = $activity ? $rows->map(fn ($row) => $tab === 'logs' ? ($row['outcome'] ?? '') : ($row['status'] ?? ''))->filter()->unique()->sort()->values() : collect();
        $rows = $rows->filter(function ($row) use ($search, $activity, $tab) {
            if ($search === '') {
                return true;
            }
            if ($activity) {
                return mb_strtolower($tab === 'logs' ? ($row['queue_id'] ?? '') : ($row['name'] ?? '')) === $search;
            }

            return str_contains(mb_strtolower(is_array($row) ? ($row['name'] ?? $row['domain'] ?? '') : $row->name), $search);
        })->values();
        if (! empty($filters['status'])) {
            $rows = $rows->filter(fn ($row) => (is_array($row) ? ($tab === 'logs' ? ($row['outcome'] ?? '') : ($row['status'] ?? '')) : $row->status) === $filters['status'])->values();
        }
        $perPage = (int) ($filters['per_page'] ?? 20);
        $total = $rows->count();
        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil($total / $perPage)));
        $rows = $rows->slice(($page - 1) * $perPage, $perPage);
        $data = compact('groups', 'group', 'tab', 'accounts', 'account', 'resources', 'mailDomains', 'mailboxes', 'webDomains', 'filters', 'rows', 'checkedAt', 'ready', 'forwardLimit', 'counts', 'statisticsUnavailable', 'period', 'webmailLinks', 'webmailStatuses', 'spamPolicy', 'rdns', 'lists', 'page', 'perPage', 'total', 'sendingLimits', 'sendingPolicies', 'activitySnapshot', 'activityOptions');
        if ($request->expectsJson()) {
            return response()->json(['html' => view('client-email-content', $data)->render()])->header('Cache-Control', 'no-store, private');
        }

        return response()->view('client-email', $data)->header('Cache-Control', 'no-store, private');
    }

    public function export(Request $request): StreamedResponse
    {
        $data = $request->validate(['account' => ['required', 'integer', 'min:1'], 'kind' => ['required', Rule::in(['domain', 'mailbox', 'alias'])], 'q' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'string', 'max:32', 'regex:/\A[a-z_]+\z/']]);
        $account = $this->ownedAccount($request, (int) $data['account']);
        $query = MailResource::query()->where('hosting_account_id', $account->id)->where('kind', $data['kind'])->where('present', true)->orderBy('name');
        if (! empty($data['q'])) {
            $query->where('name', 'like', '%'.$data['q'].'%');
        }

        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }

        return response()->streamDownload(function () use ($query): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['Name', 'Kind', 'Status', 'Quota MiB'], escape: '');
            foreach ($query->cursor() as $resource) {
                $values = [$resource->name, $resource->kind, $resource->status, (string) ($resource->quota_bytes / 1048576)];
                fputcsv($stream, array_map(fn ($value) => preg_match('/^[=+@\-\t\r]/', $value) ? "'".$value : $value, $values), escape: '');
            }
            fclose($stream);
        }, 'email-resources.csv', ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-store, private']);
    }

    public function store(StoreClientMailOperationRequest $request, MailManagerController $admin): JsonResponse
    {
        $data = $request->validated();
        $account = $this->ownedAccount($request, (int) $data['hosting_account_id']);
        $request->headers->set('Accept', 'application/json');

        return DB::transaction(function () use ($request, $data, $account, $admin): JsonResponse {
            $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->lockForUpdate()->findOrFail($account->id);
            foreach (['resource_id', 'delegate_id'] as $key) {
                if (! empty($data[$key])) {
                    MailResource::query()->where('hosting_account_id', $account->id)->where('present', true)->where('managed', true)->lockForUpdate()->findOrFail($data[$key]);
                }
            }
            if (! in_array($data['action'], ['domain_create', 'mailbox_create', 'alias_create'], true) && empty($data['resource_id'])) {
                throw ValidationException::withMessages(['resource_id' => 'Select an owned mail resource.']);
            }
            $admin->store($request);
            $operation = MailOperation::query()->where('hosting_account_id', $account->id)->where('requested_by', $request->user()->id)->latest('id')->firstOrFail();

            return response()->json(['progress_url' => route('client.email.progress', $operation->id, absolute: false)], 202)->header('Cache-Control', 'no-store, private');
        });
    }

    public function refresh(Request $request): JsonResponse
    {
        $data = $request->validate(['hosting_account_id' => ['required', 'integer', 'min:1'], 'action' => ['nullable', Rule::in(['check', 'rdns_check'])]]);
        $account = $this->ownedAccount($request, (int) $data['hosting_account_id']);

        return DB::transaction(function () use ($request, $account, $data): JsonResponse {
            MailServerState::query()->lockForUpdate()->find(1);
            if (MailOperation::query()->whereIn('status', ['queued', 'running'])->exists()) {
                throw ValidationException::withMessages(['operation' => 'A mail operation is pending. Wait for it to complete before refreshing.']);
            }
            $operation = MailOperation::query()->create(['hosting_account_id' => $account->id, 'requested_by' => $request->user()->id, 'action' => $data['action'] ?? 'check', 'status' => 'queued', 'stage' => 'queued', 'message' => 'Waiting for mail verification.', 'payload' => []]);

            return response()->json(['progress_url' => route('client.email.progress', $operation->id, absolute: false)], 202)->header('Cache-Control', 'no-store, private');
        });
    }

    private function clientFailureMessage(MailOperation $operation): string
    {
        $reasons = [
            'Revoke panel-managed mailbox delegates before suspending, removing or changing local routing for this resource.' => 'Revoke mailbox sharing before changing routing, suspending, or deleting this resource.',
            'Mail foundation is not verified. No mail change was applied.' => 'The mail service is not verified. Ask your administrator to refresh and verify it.',
            'Mail resource changed since review. Refresh before applying this action.' => 'This resource changed. Refresh the mail list and review the action again.',
            'Remove mailboxes and aliases before removing this mail domain.' => 'Remove the domain’s mailboxes and aliases before deleting its mail domain.',
            'Select an enabled local mail domain first.' => 'Select a domain with local mail delivery enabled.',
            'Mail address already exists and will not be overwritten.' => 'This mail address already exists. Choose another name or manage the existing resource.',
            'Mail domain already exists and will not be adopted.' => 'This mail domain already exists. Refresh the list and select the existing domain.',
            'The hosting package mailbox limit has been reached.' => 'Your hosting package mailbox limit has been reached. Contact your administrator.',
            'Enable local routing for this mail domain before resuming a mailbox.' => 'Enable local delivery for this domain before resuming its mailbox.',
            'Remove or change aliases forwarding to this mailbox first.' => 'Remove or change aliases forwarding to this mailbox before deleting it.',
        ];
        $reason = $reasons[$operation->message] ?? 'No successful result was confirmed. Ask your administrator to review the private journal before retrying.';

        return "Mail operation #{$operation->id} failed. {$reason}";
    }

    public function progress(Request $request, int $id): JsonResponse
    {
        $this->authorizeClient($request);
        $operation = MailOperation::query()->whereIn('hosting_account_id', $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES)->select('id'))->findOrFail($id);
        $done = ! in_array($operation->status, ['queued', 'running'], true);
        $failed = $done && $operation->status !== 'completed';
        $result = ['done' => $done, 'failed' => $failed, 'message' => $failed ? $this->clientFailureMessage($operation) : ($done ? 'Mail operation completed. Review the updated results.' : 'Mail operation is queued or running.')];
        $result += ['operation_id' => $operation->id, 'status' => $operation->status, 'stage' => $operation->stage];
        if ($operation->action === 'mailbox_explore') {
            abort_unless($operation->requested_by === (int) $request->user()->id, 404);
            if ($done && ! $failed) {
                $result['messages'] = array_slice($operation->payload['messages'] ?? [], 0, 50);
                $result['mailbox'] = $operation->payload['mailbox'] ?? '';
                $result['folder'] = $operation->payload['folder'] ?? '';
                $count = count($result['messages']);
                $result['message'] = $count > 0 ? "Search completed. Showing {$count} matching messages (maximum 50)." : 'Search completed. No messages match your filters.';
            }
        }

        return response()->json($result)->header('Cache-Control', 'no-store, private');
    }

    public function lists(Request $request, MailmanLists $lists): JsonResponse
    {
        abort_unless(PanelFeatureSettings::current()['mailing_lists_enabled'], 404);

        $data = $request->validate(['hosting_account_id' => ['required', 'integer', 'min:1'], 'action' => ['required', Rule::in(['create', 'invite', 'remove', 'moderate'])], 'name' => ['required', 'regex:/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/'], 'email' => ['required_if:action,invite', 'nullable', 'email:rfc', 'max:254'], 'member' => ['required_if:action,remove', 'nullable', 'integer', 'min:1'], 'post' => ['required_if:action,moderate', 'nullable', 'integer', 'min:1'], 'decision' => ['required_if:action,moderate', 'nullable', Rule::in(['accept', 'discard'])]]);
        $account = $this->ownedAccount($request, (int) $data['hosting_account_id']);
        abort_unless($this->listDomainOwned($account, $lists), 403);
        try {
            match ($data['action']) {
                'create' => $lists->create($data['name']),
                'invite' => $lists->invite($data['name'], $data['email']),
                'remove' => $lists->remove($data['name'], (int) $data['member']),
                'moderate' => $lists->moderate($data['name'], (int) $data['post'], $data['decision']),
            };
        } catch (DomainException $error) {
            throw ValidationException::withMessages(['list' => 'The mailing-list operation could not be confirmed. Refresh before retrying.']);
        }

        return response()->json(['message' => 'Mailing-list operation completed. Invitations require recipient confirmation.'])->header('Cache-Control', 'no-store, private');
    }
}
