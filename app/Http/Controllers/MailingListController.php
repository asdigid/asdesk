<?php

namespace App\Http\Controllers;

use App\MailmanLists;
use App\PanelFeatureSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use DomainException;

class MailingListController extends Controller
{
    public function store(Request $request, MailmanLists $lists): RedirectResponse
    {
        abort_unless(PanelFeatureSettings::current()['mailing_lists_enabled'], 404);

        $data = $request->validate([
            'action' => ['required', Rule::in(['create', 'invite', 'remove', 'moderate'])],
            'name' => ['required', 'string', 'max:63', 'regex:/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/'],
            'email' => ['required_if:action,invite', 'nullable', 'email:rfc', 'max:254'],
            'member' => ['required_if:action,remove', 'nullable', 'integer', 'min:1'],
            'post' => ['required_if:action,moderate', 'nullable', 'integer', 'min:1'],
            'decision' => ['required_if:action,moderate', 'nullable', Rule::in(['accept', 'discard'])],
        ]);

        try {
            match ($data['action']) {
                'create' => $lists->create($data['name']),
                'invite' => $lists->invite($data['name'], $data['email']),
                'remove' => $lists->remove($data['name'], (int) $data['member']),
                'moderate' => $lists->moderate($data['name'], (int) $data['post'], $data['decision']),
            };
        } catch (DomainException $error) {
            return back()->withErrors(['mailing_list' => $error->getMessage()]);
        }

        return redirect()->route('admin.email.index', ['tab' => 'mailing_lists', 'list_name' => $data['name']])
            ->with('mailing_list_status', match ($data['action']) {
                'create' => 'Private mailing list created.',
                'invite' => 'Invitation requested. The recipient must confirm before joining.',
                'remove' => 'Subscription removed.',
                'moderate' => $data['decision'] === 'accept' ? 'Post approved for delivery.' : 'Post discarded.',
            });
    }
}
