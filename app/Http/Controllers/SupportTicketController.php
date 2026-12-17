<?php

namespace App\Http\Controllers;

use App\Models\Reseller;
use App\OutboundMail;
use App\Support\ResellerTicketQueue;
use App\Support\SupportSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SupportTicketController extends Controller
{
    private function client(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && ! $user->is_admin && $user->clientAccounts()->exists(), 403);
    }

    private function reseller(Request $request, bool $lock = false): Reseller
    {
        $reseller = Reseller::forLogin($request->user(), $lock);
        abort_unless($reseller->allows('support'), 403);

        return $reseller;
    }

    private function scopedTickets(Request $request, bool $staff, ?Reseller $reseller): Builder
    {
        $query = DB::table('support_tickets');
        if ($reseller) {
            $query->whereIn('hosting_account_id', $reseller->accounts()->select('id'));
        } elseif (! $staff) {
            $query->where('user_id', $request->user()->id);
        }

        return $query;
    }

    private function messages(bool $staff, ?Reseller $reseller): Builder
    {
        return DB::table('support_messages')->when(! $staff, fn (Builder $query) => $query->where(function (Builder $visible) use ($reseller): void {
            $visible->where('internal', false);
            if ($reseller) {
                $visible->orWhere('reseller_id', $reseller->id);
            }
        }));
    }

    public function index(Request $request): Response
    {
        $staff = $request->routeIs('admin.support-inbox.*');
        $reseller = $request->routeIs('reseller.support.*') ? $this->reseller($request) : null;
        if (! $staff && ! $reseller) {
            $this->client($request);
        }

        $query = $this->scopedTickets($request, $staff, $reseller);
        $selected = $request->route('ticket');
        $awaitingReply = $reseller !== null && ! $selected && $request->boolean('awaiting_reply');
        if ($awaitingReply) {
            $query = ResellerTicketQueue::for($reseller);
        }
        $ticket = $selected ? (clone $query)->where('id', $selected)->first() : null;
        abort_if($selected && ! $ticket, 404);

        $accounts = $staff || $reseller || $ticket ? collect() : $request->user()->clientAccounts()->orderBy('username')->get();
        $tickets = $ticket ? null : $query->select('support_tickets.*')->addSelect([
            'latest_message' => $this->messages($staff, $reseller)->select('body')
                ->whereColumn('support_ticket_id', 'support_tickets.id')->latest('id')->limit(1),
        ])->when($staff, fn (Builder $query) => $query->orderByRaw('CASE WHEN escalated_at IS NOT NULL AND status <> ? THEN 0 ELSE 1 END', ['closed']))
            ->latest('updated_at')->latest('id')->paginate(20)->withQueryString();
        $accountIds = $tickets?->pluck('hosting_account_id')->filter()->unique() ?? collect([$ticket?->hosting_account_id])->filter();
        $ticketAccounts = $staff || $reseller
            ? DB::table('hosting_accounts')->whereIn('id', $accountIds)->get(['id', 'username', 'primary_domain'])->keyBy('id')
            : $accounts->keyBy('id');

        return response()->view($staff ? 'admin-support-inbox' : ($reseller ? 'reseller-support' : 'client-support'), [
            'staff' => $staff,
            'awaitingReply' => $awaitingReply,
            'reseller' => $reseller,
            'tickets' => $tickets,
            'ticketAccounts' => $ticketAccounts,
            'ticket' => $ticket,
            'messages' => $ticket ? $this->messages($staff, $reseller)->where('support_ticket_id', $ticket->id)->latest('id')->paginate(30) : null,
            'accounts' => $accounts,
            'canOpenReseller' => ! $staff && ! $reseller && $request->user()->canAccessWorkspace('reseller'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->client($request);
        $input = $request->validate([
            'account' => 'required|integer',
            'subject' => 'required|string|max:150',
            'body' => 'required|string|max:10000',
        ]);
        $account = $request->user()->clientAccounts()->findOrFail($input['account']);
        $ticket = DB::transaction(function () use ($request, $input, $account) {
            $id = DB::table('support_tickets')->insertGetId([
                'user_id' => $request->user()->id,
                'hosting_account_id' => $account->id,
                'subject' => $input['subject'],
                'status' => 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->message($id, false, $input['body']);

            return $id;
        });
        $this->notify(SupportSettings::inbox(), $ticket);

        return redirect()->route('client.support.show', $ticket);
    }

    public function update(Request $request, int $ticket): RedirectResponse
    {
        $staff = $request->routeIs('admin.support-inbox.*');
        $delegated = $request->routeIs('reseller.support.*');
        if (! $staff && ! $delegated) {
            $this->client($request);
        }

        $input = $request->validate([
            'action' => ['required', Rule::in($delegated ? ['reply', 'note', 'escalate', 'close'] : ['reply', 'close'])],
            'body' => ['required_if:action,reply,note,escalate', 'nullable', 'string', 'max:10000'],
        ]);
        $action = $input['action'];
        $recipient = DB::transaction(function () use ($request, $ticket, $staff, $delegated, $input, $action): ?string {
            $reseller = $delegated ? $this->reseller($request, true) : null;
            $query = $this->scopedTickets($request, $staff, $reseller)->where('id', $ticket);
            $record = $query->lockForUpdate()->first();
            abort_unless($record, 404);
            if ($delegated) {
                $account = DB::table('hosting_accounts')->where('id', $record->hosting_account_id)->lockForUpdate()->first();
                abort_unless($account && (int) $account->reseller_id === $reseller->id, 404);
            }
            abort_if($record->status === 'closed', 409, 'This ticket is closed.');

            if ($action === 'escalate' && $record->escalated_at !== null) {
                return null;
            }
            if ($action !== 'close') {
                $this->message($ticket, $staff || $delegated, $input['body'], $reseller, in_array($action, ['note', 'escalate'], true));
            }
            $query->update(match ($action) {
                'escalate' => ['escalated_at' => now(), 'status' => 'open', 'updated_at' => now()],
                'note' => ['updated_at' => now()],
                'close' => ['status' => 'closed', 'updated_at' => now()],
                default => ['status' => $staff || $delegated ? 'waiting_client' : 'open', 'updated_at' => now()],
            });

            $reseller?->record($request->user()->id, match ($action) {
                'escalate' => 'Escalated support ticket #'.$ticket.' to Admin',
                'note' => 'Added an internal note to support ticket #'.$ticket,
                'close' => 'Closed support ticket #'.$ticket,
                default => 'Replied to support ticket #'.$ticket,
            });

            return match (true) {
                $action === 'note' => null,
                $action === 'escalate' || (! $staff && ! $delegated) => SupportSettings::inbox(),
                default => $record->user_id ? DB::table('users')->where('id', $record->user_id)->value('email') : null,
            };
        }, 3);

        $this->notify($recipient, $ticket);

        return redirect()->route(($staff ? 'admin.support-inbox' : ($delegated ? 'reseller.support' : 'client.support')).'.show', $ticket);
    }

    private function message(int $ticket, bool $staff, string $body, ?Reseller $reseller = null, bool $internal = false): void
    {
        DB::table('support_messages')->insert([
            'support_ticket_id' => $ticket,
            'staff' => $staff,
            'body' => $body,
            'author_role' => $reseller ? 'reseller' : null,
            'reseller_id' => $reseller?->id,
            'internal' => $internal,
            'created_at' => now(),
        ]);
    }

    private function notify(?string $email, int $ticket): void
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            OutboundMail::mailer()?->raw("Support ticket #{$ticket} was updated. Sign in to ASDesk to view it.", function ($mail) use ($email, $ticket): void {
                $mail->to($email)->subject("ASDesk support ticket #{$ticket}");
            });
        } catch (\Throwable $error) {
            report($error);
        }
    }
}
