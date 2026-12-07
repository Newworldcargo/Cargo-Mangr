<?php

namespace Modules\Reports\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Services\BranchAccessService;

class OperationalReports
{
    public function allowed(User $user, string $report, string $action = 'view'): bool
    {
        return app(BranchAccessService::class)->isTopAdmin($user) || $user->can($action.'-'.$report.'-reports');
    }

    public function branches(User $user)
    {
        return Branch::whereIn('id', app(BranchAccessService::class)->branchIdsFor($user))->orderBy('name')->get(['id', 'name']);
    }

    public function query(User $user, ?int $branch = null)
    {
        $query = DB::table('operational_report_entries')->whereIn('branch_id', app(BranchAccessService::class)->branchIdsFor($user));
        if ($branch) $query->where('branch_id', $branch);
        return $query;
    }

    public function summary(User $user, string $report, string $month, ?int $branch, string $currency): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month)->toDateString();
        $end = CarbonImmutable::parse($start)->addMonth()->toDateString();
        $base = $this->query($user, $branch);
        $period = fn ($kind) => (clone $base)->where('kind', $kind)->where('event_date', '>=', $start)->where('event_date', '<', $end);
        $sections = [];
        if ($report === 'customer-care') {
            $contacts = $period('contact');
            $sections[] = ['title' => 'Client engagement', 'headers' => ['Measure', 'Total', 'Air', 'Sea'], 'rows' => collect([
                'Unique clients engaged' => null, 'Zambia clients engaged' => 'Zambia', 'Zimbabwe clients engaged' => 'Zimbabwe',
            ])->map(function ($market, $label) use ($contacts) {
                $q = clone $contacts;
                if ($market) $q->where('market', $market);
                return [$label, (clone $q)->distinct()->count('client_id'), (clone $q)->where('cargo_mode', 'Air')->distinct()->count('client_id'), (clone $q)->where('cargo_mode', 'Sea')->distinct()->count('client_id')];
            })->values()->all()];
            foreach (['Consignments received' => $period('arrival'), 'Reminders sent' => (clone $contacts)->where('entry_type', 'Reminder')] as $label => $q) {
                $sections[0]['rows'][] = [$label, (clone $q)->count(), (clone $q)->where('cargo_mode', 'Air')->count(), (clone $q)->where('cargo_mode', 'Sea')->count()];
            }
            $contactStats = (clone $contacts)->select('officer_id')->selectRaw("COUNT(DISTINCT client_id) AS clients, COUNT(*) AS contacts, SUM(CASE WHEN entry_type = 'Reminder' THEN 1 ELSE 0 END) AS reminders, COUNT(DISTINCT CASE WHEN cargo_mode = 'Air' THEN client_id END) AS air, COUNT(DISTINCT CASE WHEN cargo_mode = 'Sea' THEN client_id END) AS sea")->groupBy('officer_id')->get()->keyBy('officer_id');
            $caseStats = (clone $base)->where('kind', 'case')->where('event_date', '<', $end)->select('officer_id')->selectRaw("SUM(CASE WHEN event_date >= ? AND entry_type = 'Complaint' THEN 1 ELSE 0 END) AS complaints, SUM(CASE WHEN resolved_date >= ? AND resolved_date < ? THEN 1 ELSE 0 END) AS resolved, SUM(CASE WHEN resolved_date IS NULL OR resolved_date >= ? THEN 1 ELSE 0 END) AS open_cases", [$start, $start, $end, $end])->groupBy('officer_id')->get()->keyBy('officer_id');
            $officers = $contactStats->keys()->merge($caseStats->keys())->filter()->unique();
            $names = DB::table('users')->whereIn('id', $officers)->pluck('name', 'id');
            $rows = [];
            foreach ($officers as $id) {
                $contact = $contactStats[$id] ?? null;
                $case = $caseStats[$id] ?? null;
                $rows[] = [$names[$id] ?? 'Former officer', $contact->clients ?? 0, $contact->air ?? 0, $contact->sea ?? 0, $contact->contacts ?? 0, $contact->reminders ?? 0, $case->complaints ?? 0, $case->resolved ?? 0, $case->open_cases ?? 0];
            }
            $sections[] = ['title' => 'Officer activity', 'headers' => ['Officer', 'Unique clients', 'Air clients', 'Sea clients', 'Contacts', 'Reminders', 'Complaints opened', 'Cases resolved', 'Open at month end'], 'rows' => $rows];
            $rows = [];
            foreach (['All cases' => null, 'Complaints' => 'Complaint'] as $label => $type) {
                $q = (clone $base)->where('kind', 'case');
                if ($type) $q->where('entry_type', $type);
                $rows[] = [$label, $this->unresolved($q, $start)->count(), (clone $q)->where('event_date', '>=', $start)->where('event_date', '<', $end)->count(), (clone $q)->where('resolved_date', '>=', $start)->where('resolved_date', '<', $end)->count(), $this->unresolved($q, $end)->count()];
            }
            $sections[] = ['title' => 'Case movement', 'headers' => ['Type', 'Opening unresolved', 'New', 'Resolved', 'Closing unresolved'], 'rows' => $rows];
        } elseif ($report === 'copperbelt-deliveries') {
            $rows = $period('delivery')->where('status', 'Delivered')->select('destination')->selectRaw("SUM(CASE WHEN cargo_mode = 'Air' THEN 1 ELSE 0 END) AS air, SUM(CASE WHEN cargo_mode = 'Sea' THEN 1 ELSE 0 END) AS sea, COUNT(*) AS total")->groupBy('destination')->orderBy('destination')->get()->map(fn ($r) => [$r->destination, $r->air, $r->sea, $r->total])->all();
            $sections[] = ['title' => 'Completed deliveries', 'headers' => ['Destination', 'Air', 'Sea', 'Total'], 'rows' => $rows];
            if ($rows) $sections[0]['rows'][] = ['TOTAL', array_sum(array_column($rows, 1)), array_sum(array_column($rows, 2)), array_sum(array_column($rows, 3))];
            $trips = $period('trip')->select('driver_id')->selectRaw('COUNT(*) AS total')->groupBy('driver_id')->get();
            $drivers = DB::table('drivers')->whereIn('id', $trips->pluck('driver_id'))->pluck('name', 'id');
            $sections[] = ['title' => 'Trips departed', 'headers' => ['Driver', 'Trips'], 'rows' => $trips->map(fn ($r) => [$drivers[$r->driver_id] ?? 'Former driver', $r->total])->all()];
            if ($trips->isNotEmpty()) $sections[1]['rows'][] = ['TOTAL', $trips->sum('total')];
        } else {
            $q = $period('storage')->where('currency', $currency);
            $sums = "SUM(CASE WHEN entry_type = 'Billed' AND cargo_mode = 'Air' THEN amount ELSE 0 END) AS air, SUM(CASE WHEN entry_type = 'Billed' AND cargo_mode = 'Sea' THEN amount ELSE 0 END) AS sea, SUM(CASE WHEN entry_type = 'Billed' THEN amount ELSE 0 END) AS billed, SUM(CASE WHEN entry_type = 'Received' AND cargo_mode = 'Air' THEN amount ELSE 0 END) AS air_received, SUM(CASE WHEN entry_type = 'Received' AND cargo_mode = 'Sea' THEN amount ELSE 0 END) AS sea_received, SUM(CASE WHEN entry_type = 'Received' THEN amount ELSE 0 END) AS received, SUM(CASE WHEN entry_type = 'Waiver' THEN amount ELSE 0 END) AS waivers, SUM(CASE WHEN entry_type = 'Billed' THEN amount WHEN entry_type = 'Waiver' THEN -amount ELSE 0 END) AS net";
            $records = (clone $q)->select('destination')->selectRaw($sums)->groupBy('destination')->orderBy('destination')->get();
            if ($records->isNotEmpty()) {
                $total = (clone $q)->selectRaw($sums)->first();
                $total->destination = 'TOTAL';
                $records->push($total);
            }
            $rows = $records->map(fn ($r) => array_merge([$r->destination], array_map(fn ($key) => number_format($r->$key, 2), ['air', 'sea', 'billed', 'air_received', 'sea_received', 'received', 'waivers', 'net'])))->all();
            $sections[] = ['title' => 'Storage fees ('.$currency.')', 'headers' => ['Destination', 'Air billed', 'Sea billed', 'Total billed', 'Air received', 'Sea received', 'Total received', 'Waivers', 'Net billed'], 'rows' => $rows];
        }
        return $sections;
    }

    private function unresolved($query, string $before)
    {
        return (clone $query)->where('event_date', '<', $before)->where(fn ($q) => $q->whereNull('resolved_date')->orWhere('resolved_date', '>=', $before));
    }
}
