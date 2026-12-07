<?php

namespace Modules\Reports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Client;
use Modules\Reports\Services\OperationalReports;
use Modules\Reports\Services\ReportCatalogue;

class OperationalReportController extends Controller
{
    public function __construct(private OperationalReports $reports) {}

    public function directory(Request $request)
    {
        $catalogue = collect(ReportCatalogue::all())->filter(fn ($definition, $key) => $this->reports->allowed($request->user(), $key));
        abort_unless($catalogue->isNotEmpty() || $request->user()->can('view-nwc-reports'), 403);
        return view('reports::index', compact('catalogue'));
    }

    private function authorizeReport(Request $request, string $report, string $action = 'view'): array
    {
        $definition = ReportCatalogue::get($report);
        abort_unless($this->reports->allowed($request->user(), $report) && $this->reports->allowed($request->user(), $report, $action), 403);
        return $definition;
    }

    private function filters(Request $request): array
    {
        $branches = $this->reports->branches($request->user());
        $currencies = DB::table('currencies')->where('status', 1)->orderBy('code')->pluck('code')->all();
        $request->validate(['month' => ['nullable', 'date_format:Y-m'], 'branch_id' => ['nullable', 'integer', Rule::in($branches->pluck('id')->all())], 'currency' => ['nullable', Rule::in($currencies)], 'q' => ['nullable', 'string', 'max:100']]);
        $month = $request->input('month') ?: now()->format('Y-m');
        $branch = $request->filled('branch_id') ? (int) $request->branch_id : null;
        $currency = $request->input('currency') ?: (in_array('ZMW', $currencies) ? 'ZMW' : ($currencies[0] ?? 'USD'));
        return compact('branches', 'currencies', 'month', 'branch', 'currency');
    }

    private function registerQuery(Request $request, string $kind, array $filters)
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $filters['month']);
        $query = $this->reports->query($request->user(), $filters['branch'])->where('kind', $kind)->where('event_date', '<', $start->addMonth()->toDateString());
        if ($kind !== 'case') $query->where('event_date', '>=', $start->toDateString());
        if ($kind === 'storage') $query->where('currency', $filters['currency']);
        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->q), '%_\\').'%';
            $query->where(fn ($q) => $q->where('reference', 'like', $term)->orWhere('destination', 'like', $term));
        }
        return $query;
    }

    public function show(Request $request, string $report)
    {
        $definition = $this->authorizeReport($request, $report);
        $filters = $this->filters($request);
        $kind = $request->input('register', $definition['kinds'][0]);
        abort_unless(in_array($kind, $definition['kinds'], true), 404);
        $sections = $this->reports->summary($request->user(), $report, $filters['month'], $filters['branch'], $filters['currency']);
        $entries = $this->registerQuery($request, $kind, $filters)->orderByDesc('event_date')->orderByDesc('id')->paginate(30)->withQueryString();
        $customers = Client::whereIn('id', $entries->pluck('client_id')->filter())->pluck('name', 'id');
        $officers = DB::table('users')->whereIn('id', $entries->pluck('officer_id')->filter())->pluck('name', 'id');
        $canManage = $this->reports->allowed($request->user(), $report, 'manage');
        $canExport = $this->reports->allowed($request->user(), $report, 'export');
        return view('reports::show', compact('report', 'definition', 'filters', 'sections', 'entries', 'kind', 'customers', 'officers', 'canManage', 'canExport'));
    }

    private function options(Request $request): array
    {
        $branches = $this->reports->branches($request->user());
        $ids = $branches->pluck('id');
        $officers = DB::table('users')->where(function ($q) use ($ids, $request) {
            $q->whereIn('id', DB::table('staffs')->whereIn('branch_id', $ids)->select('user_id'))
                ->orWhereIn('id', DB::table('branches')->whereIn('id', $ids)->select('user_id'))
                ->orWhere('id', $request->user()->id);
        })->orderBy('name')->get(['id', 'name']);
        $drivers = DB::table('drivers')->whereIn('branch_id', $ids)->where('is_archived', 0)->orderBy('name')->get(['id', 'name']);
        $currencies = DB::table('currencies')->where('status', 1)->orderBy('code')->pluck('code');
        return compact('branches', 'officers', 'drivers', 'currencies');
    }

    public function edit(Request $request, string $report, string $kind, ?int $id = null)
    {
        $definition = $this->authorizeReport($request, $report, 'manage');
        abort_unless(in_array($kind, $definition['kinds'], true), 404);
        $entry = $id ? $this->reports->query($request->user())->where('kind', $kind)->where('id', $id)->first() : null;
        abort_if($id && !$entry, 404);
        $values = $entry ? array_merge(json_decode($entry->details, true), (array) $entry) : ['event_date' => now()->toDateString(), 'reference' => $kind === 'contact' ? 'CT-'.Str::upper(Str::random(12)) : '', 'officer_id' => $request->user()->id];
        $fields = ReportCatalogue::fields($kind);
        $options = $this->options($request);
        $customerName = !empty($values['client_id']) ? Client::whereKey($values['client_id'])->value('name') : '';
        return view('reports::entry', compact('report', 'definition', 'kind', 'entry', 'values', 'fields', 'options', 'customerName'));
    }

    public function customers(Request $request, string $report)
    {
        $this->authorizeReport($request, $report, 'manage');
        $branches = $this->reports->branches($request->user())->pluck('id')->all();
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'branch_id' => ['required', 'integer', Rule::in($branches)]]);
        $term = '%'.addcslashes(trim($data['q']), '%_\\').'%';
        return response()->json(Client::where('is_archived', 0)->where('branch_id', $data['branch_id'])->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('responsible_mobile', 'like', $term)->orWhere('email', 'like', $term))->orderBy('name')->limit(20)->get(['id', 'name', 'responsible_mobile']));
    }

    public function entry(Request $request, string $report, string $kind, int $id)
    {
        $definition = $this->authorizeReport($request, $report);
        abort_unless(in_array($kind, $definition['kinds'], true), 404);
        $entry = $this->reports->query($request->user())->where('kind', $kind)->where('id', $id)->first();
        abort_unless($entry, 404);
        $values = array_merge(json_decode($entry->details, true), (array) $entry);
        if ($entry->client_id) $values['client_id'] = Client::whereKey($entry->client_id)->value('name') ?? 'Customer #'.$entry->client_id;
        if ($entry->officer_id) $values['officer_id'] = DB::table('users')->where('id', $entry->officer_id)->value('name') ?? 'Former officer';
        if ($entry->driver_id) $values['driver_id'] = DB::table('drivers')->where('id', $entry->driver_id)->value('name') ?? 'Former driver';
        $fields = ReportCatalogue::fields($kind);
        $canManage = $this->reports->allowed($request->user(), $report, 'manage');
        $history = AuditLog::with('user')->where('auditable_type', \Modules\Reports\Entities\OperationalReportEntry::class)->where('auditable_id', $id)->latest()->paginate(10);
        return view('reports::record', compact('report', 'definition', 'kind', 'entry', 'values', 'fields', 'canManage', 'history'));
    }

    public function store(Request $request, string $report, string $kind, ?int $id = null)
    {
        $this->authorizeReport($request, $report, 'manage');
        abort_unless(in_array($kind, ReportCatalogue::get($report)['kinds'], true), 404);
        $options = $this->options($request);
        $rules = ['branch_id' => ['required', 'integer', Rule::in($options['branches']->pluck('id')->all())], 'version' => [$id ? 'required' : 'nullable', 'integer', 'min:1']];
        $optional = ['notes', 'target_date', 'resolved_date', 'resolution', 'approval_ref', 'pod_ref', 'consignment_ref', 'batch_ref'];
        foreach (ReportCatalogue::fields($kind) as $field => $definition) {
            $rules[$field] = [in_array($field, $optional) ? 'nullable' : 'required'];
            $type = $definition[1];
            if ($type === 'date') $rules[$field][] = 'date_format:Y-m-d';
            elseif ($type === 'select') $rules[$field][] = Rule::in($definition[2]);
            elseif ($type === 'customer') {
                $rules[$field][] = 'integer';
                $rules[$field][] = Rule::exists('clients', 'id')->where('branch_id', $request->branch_id)->where('is_archived', 0);
            } elseif (in_array($type, ['officer', 'driver'])) {
                $rules[$field][] = 'integer';
                $rules[$field][] = Rule::in($options[$type === 'officer' ? 'officers' : 'drivers']->pluck('id')->all());
            } elseif ($type === 'currency') $rules[$field][] = Rule::in($options['currencies']->all());
            elseif ($type === 'money') $rules[$field] = ['required', 'numeric', 'gt:0', 'max:999999999999.99', 'regex:/^\d+(\.\d{1,2})?$/'];
            else $rules[$field] = array_merge($rules[$field], ['string', 'max:'.($type === 'textarea' ? '2000' : '100')]);
        }
        if (isset($rules['resolved_date'])) $rules['resolved_date'][] = 'after_or_equal:event_date';
        $rules['event_date'][] = 'before_or_equal:today';
        if (isset($rules['resolved_date'])) $rules['resolved_date'][] = 'before_or_equal:today';
        if ($kind === 'case' && $request->filled('resolved_date')) $rules['resolution'][0] = 'required';
        if ($kind === 'delivery' && $request->status === 'Delivered') $rules['pod_ref'][0] = 'required';
        if ($kind === 'storage' && $request->entry_type === 'Waiver') $rules['approval_ref'][0] = 'required';
        $rules['reference'][] = Rule::unique('operational_report_entries')->where('branch_id', $request->branch_id)->where('kind', $kind)->ignore($id);
        $data = $request->validate($rules, ['reference.unique' => 'This reference is already recorded. Open its existing entry to make changes.'], array_map(fn ($field) => $field[0], ReportCatalogue::fields($kind)));
        if ($kind === 'delivery' && !$this->reports->query($request->user(), (int) $data['branch_id'])->where('kind', 'trip')->where('reference', $data['trip_ref'])->exists()) {
            throw ValidationException::withMessages(['trip_ref' => 'Choose the reference of a trip recorded for this branch.']);
        }
        $columns = ['branch_id', 'reference', 'event_date', 'resolved_date', 'client_id', 'officer_id', 'driver_id', 'cargo_mode', 'market', 'destination', 'entry_type', 'status', 'currency', 'amount'];
        $record = array_intersect_key($data, array_flip($columns));
        $record['details'] = json_encode(array_diff_key($data, array_flip(array_merge($columns, ['version']))));
        $record['kind'] = $kind;
        $record['updated_by'] = $request->user()->id;
        $record['updated_at'] = now();
        try {
        DB::transaction(function () use ($request, $record, $kind, $id, $data) {
            $before = null;
            if ($id) {
                $before = $this->reports->query($request->user())->where('kind', $kind)->where('id', $id)->lockForUpdate()->first();
                abort_unless($before, 404);
                if ($before->version !== (int) $data['version']) throw ValidationException::withMessages(['version' => 'This entry changed while you were editing. Reload it before saving.']);
                if ((int) $before->branch_id !== (int) $data['branch_id'] || $before->reference !== $data['reference']) throw ValidationException::withMessages(['reference' => 'The branch and reference cannot be changed after recording an entry.']);
                $record['version'] = $before->version + 1;
                DB::table('operational_report_entries')->where('id', $id)->update($record);
            } else {
                $record['created_by'] = $request->user()->id;
                $record['created_at'] = now();
                $id = DB::table('operational_report_entries')->insertGetId($record);
            }
            AuditLog::create(['user_id' => $request->user()->id, 'branch_id' => $data['branch_id'], 'event' => $before ? 'report_entry_updated' : 'report_entry_created', 'auditable_type' => \Modules\Reports\Entities\OperationalReportEntry::class, 'auditable_id' => $id, 'description' => ReportCatalogue::kindLabel($kind).': '.$data['reference'], 'old_values' => $before ? (array) $before : null, 'new_values' => $record, 'ip_address' => $request->ip()]);
        });
        } catch (\Illuminate\Database\QueryException $exception) {
            if (str_contains($exception->getMessage(), 'report_entry_reference_unique') || str_contains($exception->getMessage(), 'UNIQUE constraint failed: operational_report_entries.branch_id')) {
                throw ValidationException::withMessages(['reference' => 'This reference was already saved. Open its existing entry to make changes.']);
            }
            throw $exception;
        }
        return redirect()->route('reports.show', ['report' => $report, 'register' => $kind, 'month' => substr($data['event_date'], 0, 7), 'branch_id' => $data['branch_id'], 'currency' => $data['currency'] ?? null])->with('success', 'Entry saved.');
    }

    public function export(Request $request, string $report)
    {
        $definition = $this->authorizeReport($request, $report, 'export');
        $filters = $this->filters($request);
        $sections = $this->reports->summary($request->user(), $report, $filters['month'], $filters['branch'], $filters['currency']);
        return response()->streamDownload(function () use ($sections, $definition, $filters, $request) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");
            $write = function ($row) use ($file) {
                fputcsv($file, array_map(function ($value) {
                    $value = (string) $value;
                    return preg_match('/^[\s]*[=+@-]/u', $value) ? "'".$value : $value;
                }, $row));
            };
            $write([$definition['title'], $filters['month'], 'Recorded register entries']);
            foreach ($sections as $section) {
                $write([$section['title']]); $write($section['headers']);
                foreach ($section['rows'] as $row) $write($row);
                $write([]);
            }
            foreach ($definition['kinds'] as $kind) {
                $fields = ReportCatalogue::fields($kind);
                $write([ReportCatalogue::kindLabel($kind)]);
                $labels = array_map(fn ($key, $field) => in_array($key, ['client_id', 'officer_id', 'driver_id']) ? $field[0].' ID' : $field[0], array_keys($fields), array_values($fields));
                $write(array_merge(['Branch ID'], $labels));
                foreach ($this->registerQuery($request, $kind, $filters)->orderBy('id')->cursor() as $entry) {
                    $values = array_merge(json_decode($entry->details, true), (array) $entry);
                    $write(array_merge([$entry->branch_id], array_map(fn ($key) => $values[$key] ?? '', array_keys($fields))));
                }
            }
            fclose($file);
        }, $report.'-'.$filters['month'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
