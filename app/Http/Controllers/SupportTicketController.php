<?php

namespace App\Http\Controllers;

use App\OutboundMail;
use App\Support\SupportSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportTicketController extends Controller
{
    private function client(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && ! $user->is_admin && $user->clientAccounts()->exists(), 403);
    }

    public function index(Request $request)
    {
        $staff = $request->routeIs('admin.support-inbox.*');
        if (! $staff) {
            $this->client($request);
        }

        $query = DB::table('support_tickets')->latest('updated_at')->latest('id');
        if (! $staff) {
            $query->where('user_id', $request->user()->id);
        }

        $selected = $request->route('ticket');
        $ticket = $selected ? (clone $query)->where('id', $selected)->first() : null;
        abort_if($selected && ! $ticket, 404);

        $accounts = $staff || $ticket ? collect() : $request->user()->clientAccounts()->orderBy('username')->get();
        $tickets = $ticket ? null : $query->select('support_tickets.*')->addSelect([
            'latest_message' => DB::table('support_messages')->select('body')
                ->whereColumn('support_ticket_id', 'support_tickets.id')->latest('id')->limit(1),
        ])->paginate(20);
        $ticketAccounts = $staff && $tickets
            ? DB::table('hosting_accounts')->whereIn('id', $tickets->pluck('hosting_account_id')->filter()->unique())
                ->get(['id', 'username', 'primary_domain'])->keyBy('id')
            : $accounts->keyBy('id');

        return response()->view($staff ? 'admin-support-inbox' : 'client-support', [
            'staff' => $staff,
            'tickets' => $tickets,
            'ticketAccounts' => $ticketAccounts,
            'ticket' => $ticket,
            'messages' => $ticket ? DB::table('support_messages')->where('support_ticket_id', $ticket->id)->orderByDesc('id')->paginate(30) : null,
            'accounts' => $accounts,
            'canOpenReseller' => ! $staff && $request->user()->canAccessWorkspace('reseller'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request)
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

    public function update(Request $request, int $ticket)
    {
        $staff = $request->routeIs('admin.support-inbox.*');
        if (! $staff) {
            $this->client($request);
        }

        $input = $request->validate([
            'action' => 'required|in:reply,close',
            'body' => 'required_if:action,reply|nullable|string|max:10000',
        ]);

        $owner = DB::transaction(function () use ($request, $ticket, $staff, $input) {
            $query = DB::table('support_tickets')->where('id', $ticket);
            if (! $staff) {
                $query->where('user_id', $request->user()->id);
            }
            $record = $query->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_if($record->status === 'closed', 409, 'This ticket is closed.');

            if ($input['action'] === 'reply') {
                $this->message($ticket, $staff, $input['body']);
            }
            $query->update([
                'status' => $input['action'] === 'close' ? 'closed' : ($staff ? 'waiting_client' : 'open'),
                'updated_at' => now(),
            ]);

            return $record->user_id;
        });

        if ($staff) {
            $this->notify($owner ? DB::table('users')->where('id', $owner)->value('email') : null, $ticket);
        } else {
            $this->notify(SupportSettings::inbox(), $ticket);
        }

        return redirect()->route($staff ? 'admin.support-inbox.show' : 'client.support.show', $ticket);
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
