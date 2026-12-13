<?php

namespace App\Http\Controllers;

use App\Models\HostingAccount;
use App\Models\MailOperation;
use App\Models\MailResource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ClientMailFollowUpController extends Controller
{
    public const STATUSES = ['needs_action' => 'Needs Action', 'waiting' => 'Waiting', 'resolved' => 'Resolved'];

    private function accounts(Request $request): Builder
    {
        abort_unless($request->user() && ! $request->user()->is_admin && $request->user()->canAccessWorkspace('client'), 403);

        return $request->user()->clientAccounts()->whereIn('status', HostingAccount::CLIENT_LOGIN_STATUSES);
    }

    private function mailbox(int $account, string $name): MailResource
    {
        return MailResource::query()->where('hosting_account_id', $account)->where('name', $name)
            ->where('kind', 'mailbox')->where('managed', true)->where('present', true)->where('status', 'active')->firstOrFail();
    }

    private function assignees(MailResource $mailbox, string $folder): array
    {
        $names = [$mailbox->name];
        foreach ($mailbox->details['delegates'] ?? [] as $entry) {
            if (is_array($entry) && is_string($entry['delegate'] ?? null) && in_array($folder, $entry['folders'] ?? [], true)) {
                $names[] = $entry['delegate'];
            }
        }

        return MailResource::query()->where('hosting_account_id', $mailbox->hosting_account_id)->where('kind', 'mailbox')
            ->where('managed', true)->where('present', true)->where('status', 'active')->whereIn('name', $names)->orderBy('name')->pluck('name')->all();
    }

    public function index(Request $request): View
    {
        $accounts = $this->accounts($request)->orderBy('username')->get();
        $filters = $request->validate(['account' => ['nullable', 'integer'], 'status' => ['nullable', Rule::in(array_keys(self::STATUSES))], 'deadline' => ['nullable', Rule::in(['overdue', 'upcoming', 'none'])], 'q' => ['nullable', 'string', 'max:120']]);
        $account = isset($filters['account']) ? $accounts->firstWhere('id', (int) $filters['account']) : $accounts->first();
        abort_if(isset($filters['account']) && ! $account, 404);
        $query = DB::table('mail_follow_ups')->where('hosting_account_id', $account?->id ?? 0);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['q'])) {
            $search = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['q']).'%';
            $query->where(fn ($query) => $query->where('subject', 'like', $search)->orWhere('mailbox', 'like', $search)->orWhere('assignee', 'like', $search));
        }
        $now = CarbonImmutable::now('UTC');
        match ($filters['deadline'] ?? '') {
            'overdue' => $query->where('status', '!=', 'resolved')->where('due_at', '<', $now),
            'upcoming' => $query->where('status', '!=', 'resolved')->whereBetween('due_at', [$now, $now->addDays(7)]),
            'none' => $query->whereNull('due_at'),
            default => null,
        };
        $rows = $query->orderByDesc('updated_at')->orderByDesc('id')->simplePaginate(20)->withQueryString();
        $histories = DB::table('mail_follow_up_events')->whereIn('follow_up_id', $rows->pluck('id'))->orderByDesc('id')->get()->groupBy('follow_up_id');
        $choices = [];
        foreach ($rows as $row) {
            $mailbox = MailResource::query()->where('hosting_account_id', $row->hosting_account_id)->where('name', $row->mailbox)
                ->where('kind', 'mailbox')->where('managed', true)->where('present', true)->where('status', 'active')->first();
            $choices[$row->id] = $mailbox ? $this->assignees($mailbox, $row->folder) : [];
        }

        return view('client-mail-follow-ups', ['accounts' => $accounts, 'account' => $account, 'rows' => $rows, 'histories' => $histories, 'choices' => $choices, 'deadlineNow' => $now, 'filters' => $filters, 'statuses' => self::STATUSES]);
    }

    public function store(Request $request): JsonResponse
    {
        $accountIds = $this->accounts($request)->pluck('id');
        $data = $request->validate(['operation_id' => ['required', 'integer'], 'message_index' => ['required', 'integer', 'min:0', 'max:49']]);
        $operation = MailOperation::query()->whereIn('hosting_account_id', $accountIds)->where('requested_by', $request->user()->id)
            ->where('action', 'mailbox_explore')->where('status', 'completed')->findOrFail($data['operation_id']);
        $payload = $operation->payload;
        $message = $payload['messages'][$data['message_index']] ?? null;
        if (! is_array($message) || count($message) < 6 || ! ctype_digit((string) ($message[0] ?? ''))) {
            throw ValidationException::withMessages(['message_index' => 'Search again: this message reference is no longer available.']);
        }
        $mailbox = $this->mailbox($operation->hosting_account_id, (string) ($payload['mailbox'] ?? ''));
        $folder = (string) ($payload['folder'] ?? '');
        abort_unless(in_array($folder, ['INBOX', 'Sent', 'Drafts', 'Templates'], true), 422);
        $identity = hash('sha256', json_encode([$mailbox->id, $folder, array_slice($message, 0, 6)], JSON_THROW_ON_ERROR));
        $id = DB::transaction(function () use ($identity, $mailbox, $folder, $message, $request): int {
            $now = now();
            $created = DB::table('mail_follow_ups')->insertOrIgnore([
                'hosting_account_id' => $mailbox->hosting_account_id, 'message_key' => $identity,
                'mailbox' => $mailbox->name, 'folder' => $folder, 'message_uid' => (string) $message[0],
                'subject' => mb_substr((string) $message[5], 0, 500), 'sender' => mb_substr((string) $message[3], 0, 500),
                'status' => 'needs_action', 'revision' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $id = (int) DB::table('mail_follow_ups')->where('message_key', $identity)->value('id');
            if ($created) {
                DB::table('mail_follow_up_events')->insert(['follow_up_id' => $id, 'actor_id' => $request->user()->id, 'status' => 'needs_action', 'assignee' => null, 'note' => 'Follow-up created from Mail Explorer.', 'created_at' => $now]);
            }

            return $id;
        });

        return response()->json(['message' => 'Follow-up saved.', 'url' => route('client.email.follow-ups.index', ['account' => $mailbox->hosting_account_id], absolute: false).'#follow-up-'.$id])->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $accountIds = $this->accounts($request)->pluck('id');
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(self::STATUSES))],
            'assignee' => ['nullable', 'string', 'max:254'],
            'due_at' => ['sometimes', 'nullable', 'date_format:Y-m-d\\TH:i', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'note' => ['nullable', 'string', 'max:1000'], 'revision' => ['required', 'integer', 'min:1'],
        ]);
        DB::transaction(function () use ($request, $id, $accountIds, $data): void {
            $row = DB::table('mail_follow_ups')->whereIn('hosting_account_id', $accountIds)->lockForUpdate()->find($id);
            abort_unless($row, 404);
            abort_if($row->revision !== (int) $data['revision'], 409, 'This follow-up changed. Refresh before saving.');
            $mailbox = $this->mailbox($row->hosting_account_id, $row->mailbox);
            $assignee = $data['assignee'] ?? null;
            if ($assignee && ! in_array($assignee, $this->assignees($mailbox, $row->folder), true)) {
                throw ValidationException::withMessages(['assignee' => 'Choose an active mailbox with access to this folder. Refresh Mail if sharing changed.']);
            }
            $dueAt = array_key_exists('due_at', $data)
                ? ($data['due_at'] ? CarbonImmutable::createFromFormat('!Y-m-d\\TH:i', $data['due_at'], 'Asia/Jakarta')->utc()->format('Y-m-d H:i:s') : null)
                : $row->due_at;
            $note = trim($data['note'] ?? '');
            if ($row->status === $data['status'] && $row->assignee === $assignee && $row->due_at === $dueAt && $note === '') {
                return;
            }
            $now = now();
            DB::table('mail_follow_ups')->where('id', $id)->update(['status' => $data['status'], 'assignee' => $assignee, 'due_at' => $dueAt, 'revision' => $row->revision + 1, 'updated_at' => $now]);
            DB::table('mail_follow_up_events')->insert(['follow_up_id' => $id, 'actor_id' => $request->user()->id, 'status' => $data['status'], 'assignee' => $assignee, 'due_at' => $dueAt, 'note' => $note, 'created_at' => $now]);
        });

        return response()->json(['message' => 'Follow-up updated.'])->header('Cache-Control', 'no-store, private');
    }
}
