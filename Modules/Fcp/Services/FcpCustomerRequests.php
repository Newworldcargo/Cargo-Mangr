<?php

namespace Modules\Fcp\Services;

use Illuminate\Support\Facades\DB;
use Modules\Cargo\Services\BranchAccessService;

class FcpCustomerRequests
{
    public const CURRENCIES = ['ZMW', 'USD', 'CNY', 'AED', 'EUR', 'GBP', 'ZAR'];

    public const PAYMENT_METHODS = [
        'office_cash' => 'Cash deposit at an office',
        'atm_deposit' => 'ATM or bank deposit',
        'card' => 'Debit or credit card',
        'mobile_money' => 'Mobile money',
    ];

    public function forStaff($user)
    {
        $access = app(BranchAccessService::class);
        $query = DB::table('fcp_customer_requests');
        if (!$access->isTopAdmin($user)) {
            $query->whereIn('fcp_customer_requests.branch_id', $access->branchIdsFor($user));
        }

        return $query;
    }
}
