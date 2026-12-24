<?php

namespace App\Contracts;

use App\Models\HostingAccount;
use Illuminate\Http\Request;
use Illuminate\View\View;

interface MailingListPanel
{
    public function admin(Request $request): ?View;

    public function client(Request $request, ?HostingAccount $account, array $filters): ?View;
}
