<?php

namespace Modules\Reports\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Modules\Cargo\Services\BranchAccessService;
use Modules\Reports\Services\FinancialOverview;
use Modules\Users\Services\ImpersonationService;

final class FinancialOverviewController
{
    // Daily fees and wallet adjustments have no reliable branch attribution.
    public static function allowed(User $user): bool
    {
        return app(BranchAccessService::class)->isTopAdmin($user)
            && !app(ImpersonationService::class)->isActive();
    }

    public function __invoke(Request $request)
    {
        abort_unless(self::allowed($request->user()), 403);
        $today = now()->startOfDay();
        $dates = $request->validate([
            'start_date' => ['required_with:end_date','date_format:Y-m-d'],
            'end_date' => ['required_with:start_date','date_format:Y-m-d','after_or_equal:start_date'],
        ]);
        $start = isset($dates['start_date']) ? $request->date('start_date', '!Y-m-d') : $today->copy()->startOfMonth();
        $end = isset($dates['end_date']) ? $request->date('end_date', '!Y-m-d') : $today;
        $report = app(FinancialOverview::class)->report($start, $end);
        return response()->view('reports::financial', compact('start','end','report'))
            ->header('Cache-Control', 'private, no-store');
    }
}
