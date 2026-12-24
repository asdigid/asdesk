<?php

namespace App\Http\Controllers;

use App\OutboundMail;
use App\Support\SupportSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class SupportTicketController extends Controller
{
    private function authorizeClient(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && ! $user->is_admin && $user->clientAccounts()->exists(), 403);
    }

    private function ticketsFor(Request $request, bool $staff): Builder
    {
        $query = DB::table('support_tickets');
        if (! $staff) {
            $query->where('user_id', $request->user()->id);
        }

        return $query;
    }

    private function visibleMessages(bool $staff): Builder
    {
        $query = DB::table('support_messages');
        if (! $staff && Schema::hasColumn('support_messages', 'internal')) {
            $query->where('internal', false);
        }

        return $query;
    }

    public function index(Request $request): Response
    {
        $staff = $request->routeIs('admin.support-inbox.*');
        if (! $staff) {
            $this->authorizeClient($request);
        }

        $query = $this->ticketsFor($request, $staff);
        $selected = $request->route('ticket');
        $ticket = $selected ? (clone $query)->where('id', $selected)->first() : null;
        abort_if($selected && ! $ticket, 404);

        $accounts = $staff || $ticket
            ? collect()
            : $request->user()->clientAccounts()->orderBy('username')->get();
        $ticketsQuery = $query->select('support_tickets.*')->addSelect([
            'latest_message' => $this->visibleMessages($staff)->select('body')
                ->whereColumn('support_ticket_id', 'support_tickets.id')->latest('id')->limit(1),
        ]);
        $tickets = $ticket ? null : $ticketsQuery->latest('updated_at')->latest('id')->paginate(20)->withQueryString();
        $accountIds = $tickets?->pluck('hosting_account_id')->filter()->unique() ?? collect([$ticket?->hosting_account_id])->filter();
        $ticketAccounts = $staff
            ? DB::table('hosting_accounts')->whereIn('id', $accountIds)->get(['id', 'username', 'primary_domain'])->keyBy('id')
            : $accounts->keyBy('id');

        return response()->view($staff ? 'admin-support-inbox' : 'client-support', [
            'staff' => $staff,
            'tickets' => $tickets,
            'ticketAccounts' => $ticketAccounts,
            'ticket' => $ticket,
            'messages' => $ticket ? $this->visibleMessages($staff)->where('support_ticket_id', $ticket->id)->latest('id')->paginate(30) : null,
            'accounts' => $accounts,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeClient($request);
        $input = $request->validate([
            'account' => 'required|integer',
            'subject' => 'required|string|max:150',
            'body' => 'required|string|max:10000',
        ]);
        $account = $request->user()->clientAccounts()->findOrFail($input['account']);
        $ticket = DB::transaction(function () use ($request, $input, $account): int {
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
        if (! $staff) {
            $this->authorizeClient($request);
        }

        $input = $request->validate([
            'action' => ['required', Rule::in(['reply', 'close'])],
            'body' => ['required_if:action,reply', 'nullable', 'string', 'max:10000'],
        ]);
        $action = $input['action'];
        $recipient = DB::transaction(function () use ($request, $ticket, $staff, $input, $action): ?string {
            $query = $this->ticketsFor($request, $staff)->where('id', $ticket);
            $record = $query->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_if($record->status === 'closed', 409, 'This ticket is closed.');

            if ($action === 'reply') {
                $this->message($ticket, $staff, $input['body']);
            }
            $query->update([
                'status' => $action === 'close' ? 'closed' : ($staff ? 'waiting_client' : 'open'),
                'updated_at' => now(),
            ]);

            return $staff
                ? ($record->user_id ? DB::table('users')->where('id', $record->user_id)->value('email') : null)
                : SupportSettings::inbox();
        }, 3);

        $this->notify($recipient, $ticket);

        return redirect()->route(($staff ? 'admin.support-inbox' : 'client.support').'.show', $ticket);
    }

    private function message(int $ticket, bool $staff, string $body): void
    {
        DB::table('support_messages')->insert([
            'support_ticket_id' => $ticket,
            'staff' => $staff,
            'body' => $body,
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
