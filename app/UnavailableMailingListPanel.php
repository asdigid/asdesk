<?php

namespace App;

use App\Contracts\MailingListPanel;
use App\Models\HostingAccount;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class UnavailableMailingListPanel implements MailingListPanel
{
    public function admin(Request $request): ?View
    {
        return null;
    }

    public function client(Request $request, ?HostingAccount $account, array $filters): ?View
    {
        return null;
    }
}
