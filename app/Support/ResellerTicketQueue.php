<?php

namespace App\Support;

use App\Models\Reseller;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ResellerTicketQueue
{
    public static function for(Reseller $reseller): Builder
    {
        return DB::table('support_tickets')->whereIn('hosting_account_id', $reseller->accounts()->select('id'))
            ->where('status', 'open')->whereNull('escalated_at');
    }
}
