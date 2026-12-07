<?php

namespace Modules\Zra\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Services\BranchAccessService;
use Modules\Zra\Services\DeviceSetup;
use Modules\Zra\Services\FiscalPreparation;
use Modules\Zra\Services\SubmissionWorkflow;
use Modules\Zra\Services\VsdcClient;

class AdminController extends Controller
{
    public function __construct(private BranchAccessService $access)
    {
        $this->middleware('auth');
    }

    private function authorizeAccess(Request $request, bool $operate = false, bool $setup = false): void
    {
        $user = $request->user();
        abort_unless($user, 403);
        if ($this->access->isTopAdmin($user)) return;
        abort_if($setup, 403);
        abort_unless(in_array((int) $user->role, [User::STAFF, 2, 3], true) && $this->access->branchIdsFor($user)->isNotEmpty(), 403);
        abort_unless($user->can('view-zra-documents') || $user->can('manage-zra-documents'), 403);
        if ($operate) abort_unless($user->can('manage-zra-documents'), 403);
    }

    private function scoped(Request $request, string $table)
    {
        $query = DB::table($table);
        if ($table === 'zra_documents') $query->where('zra_documents.environment', config('zra.environment', 'sandbox'));
        if (!$this->access->isTopAdmin($request->user())) {
            $query->whereIn($table.'.branch_id', $this->access->branchIdsFor($request->user()));
        }
        return $query;
    }

    public function index(Request $request)
    {
        $this->authorizeAccess($request);
        $branches = Branch::whereIn('id', $this->access->branchIdsFor($request->user()))->orderBy('name')->get(['id', 'name']);
        $filters = $request->validate(['branch_id' => ['nullable', 'integer', Rule::in($branches->pluck('id')->all())],
            'status'=>'nullable|in:pending,attention,accepted,retried', 'search'=>'nullable|string|max:100']);
        $documents = $this->scoped($request, 'zra_documents')
            ->join('billing_invoices as invoice', 'invoice.id', '=', 'zra_documents.invoice_id')
            ->leftJoin('zra_submissions as submission', 'submission.document_id', '=', 'zra_documents.id')
            ->when(($filters['status'] ?? '') === 'pending', fn ($q) => $q->whereIn('zra_documents.state', ['prepared','queued','sending','checking']))
            ->when(($filters['status'] ?? '') === 'attention', fn ($q) => $q->where(fn ($q) => $q->whereIn('zra_documents.state', ['uncertain','retryable','blocked'])->orWhere(fn ($q) => $q->where('submission.state','queued')->whereNotNull('submission.last_error'))))
            ->when(($filters['status'] ?? '') === 'accepted', fn ($q) => $q->where('zra_documents.state', 'accepted'))
            ->when(($filters['status'] ?? '') === 'retried', fn ($q) => $q->where('submission.attempts', '>', 1))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q->where('invoice.number', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('submission.cis_invoice_number', $search)))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('zra_documents.branch_id', $id))
            ->orderByDesc('zra_documents.id')->paginate(25, [
                'zra_documents.id', 'zra_documents.invoice_id', 'zra_documents.branch_id', 'zra_documents.kind',
                'zra_documents.state', 'zra_documents.currency', 'zra_documents.total_minor',
                'zra_documents.sdc_id', 'zra_documents.receipt_number', 'zra_documents.created_at',
                'submission.id as submission_id', 'submission.state as submission_state', 'submission.attempts', 'submission.last_error', 'invoice.number as invoice_number',
            ])->withQueryString();
        $canOperate = $this->access->isTopAdmin($request->user()) || $request->user()->can('manage-zra-documents');
        $invoices = $this->scoped($request, 'billing_invoices')
            ->whereIn('status', ['issued', 'partially_paid', 'paid'])->whereNotNull('issued_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('zra_documents')->whereColumn('zra_documents.invoice_id', 'billing_invoices.id')->where('kind', 'invoice')->where('zra_documents.environment', config('zra.environment', 'sandbox')))
            ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
            ->orderByDesc('id')->paginate(25, ['id', 'number', 'currency', 'total_minor'], 'invoices_page')->withQueryString();
        $canApproveCredits = $this->access->isTopAdmin($request->user()) || $request->user()->can('approve-zra-credit-notes');
        $receiptReference = strtoupper(trim($filters['search'] ?? ''));
        $receipt = null;
        $isShipmentReceiptSearch = preg_match('/^REC-[0-9]+(?:-[0-9]+)?$/D', $receiptReference) === 1;
        if ($isShipmentReceiptSearch) {
            $table = substr_count($receiptReference, '-') === 2 ? 'shipment_payment_receipts' : 'transxns';
            $amount = $table === 'transxns' ? 'total' : 'amount';
            $status = $table === 'transxns' ? 'payment.status' : "case when payment.refunded then 'refunded' else payment.status end";
            $receipt = DB::table($table.' as payment')
                ->join('shipments as shipment', 'shipment.id', '=', 'payment.shipment_id')
                ->where('payment.receipt_number', $receiptReference)
                ->whereIn('payment.collection_branch_id', $branches->pluck('id'))
                ->when($filters['branch_id'] ?? null, fn ($query, $branch) => $query->where('payment.collection_branch_id', $branch))
                ->selectRaw($status.' as status')
                ->addSelect(['payment.receipt_number', 'payment.collection_branch_id', 'payment.currency',
                    'payment.created_at', 'payment.'.$amount.' as amount', 'shipment.code'])->first();
        }
        return view('zra::index', compact('documents', 'branches', 'canOperate', 'canApproveCredits', 'invoices') + [
            'requestKey' => (string) Str::uuid(),
            'submissionEnabled' => $this->submissionEnabled(),
            'isShipmentReceiptSearch' => $isShipmentReceiptSearch, 'receipt' => $receipt,
        ]);
    }

    public function prepare(Request $request, FiscalPreparation $preparation)
    {
        $this->authorizeAccess($request, true);
        $data = $request->validate(['invoice_id' => 'required|integer|min:1', 'request_key' => ['required', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D']]);
        abort_unless($this->scoped($request, 'billing_invoices')->where('id', $data['invoice_id'])->exists(), 404);
        return $this->perform(fn () => $preparation->invoice((int) $data['invoice_id'], $data['request_key'], $request->user()), 'zra.index', 'Invoice prepared. Awaiting fiscal mapping; this is not ZRA acceptance.');
    }

    public function evidence(Request $request)
    {
        $this->authorizeAccess($request);
        $filters = $request->validate(['outcome'=>'nullable|in:all,successful,attention',
            'reference'=>'nullable|string|max:100']);
        $branchIds = $this->access->branchIdsFor($request->user());
        $environment = config('zra.environment', 'sandbox');
        $documents = $this->scoped($request, 'zra_documents')
            ->join('zra_submissions as submission', 'submission.document_id', '=', 'zra_documents.id')
            ->join('zra_submission_evidence as evidence', 'evidence.submission_id', '=', 'submission.id')
            ->whereIn('evidence.operation', ['send', 'lookup', 'preflight', 'dispatch', 'worker', 'recovery', 'retry'])
            ->selectRaw("'invoice' as origin, submission.cis_invoice_number as reference, zra_documents.id as document_id,
                evidence.operation as endpoint, evidence.outcome, evidence.http_status, evidence.result_code, evidence.started_at, evidence.id as evidence_id, evidence.message");
        $checks = DB::table('zra_endpoint_checks')->where('environment', $environment)->whereIn('branch_id', $branchIds)
            ->selectRaw('origin, reference, null as document_id, endpoint, outcome, http_status, result_code, started_at, id as evidence_id, message');
        $entries = DB::query()->fromSub($documents->unionAll($checks), 'entries')
            ->when($filters['reference'] ?? null, fn ($query, $value) => $query->where('reference', trim($value)))
            ->when(($filters['outcome'] ?? null) === 'successful', fn ($query) => $query->whereIn('outcome', ['accepted', 'succeeded']))
            ->when(($filters['outcome'] ?? null) === 'attention', fn ($query) => $query->whereIn('outcome', ['rejected', 'failed', 'blocked', 'interrupted', 'unconfirmed']))
            ->orderByDesc('started_at')->orderByDesc('evidence_id')->orderBy('origin')->paginate(30)->withQueryString();

        return view('zra::evidence', compact('entries'));
    }

    public function setup(Request $request)
    {
        $this->authorizeAccess($request, false, true);
        $devices = DB::table('zra_devices')->orderBy('branch_id')->get([
            'id', 'branch_id', 'environment', 'state', 'tpin', 'bhf_id', 'serial_number', 'sdc_id', 'initialized_at',
        ]);
        $sandboxBranch = $this->sandboxBranch();
        return view('zra::setup', [
            'branches' => Branch::where('is_archived', 0)->orderBy('name')->get(['id', 'name']),
            'sandboxBranch' => $sandboxBranch,
            'hasBillingProfile' => $sandboxBranch && DB::table('billing_profiles')->where('branch_id', $sandboxBranch->id)->exists(),
            'devices' => $devices,
            'lastSynced' => DB::table('zra_reference_responses')->whereIn('device_id', $devices->pluck('id'))
                ->selectRaw('device_id, dataset, max(created_at) as synced_at')->groupBy('device_id', 'dataset')->get()->groupBy('device_id'),
            'connectionEnabled' => config('zra.enabled') && config('zra.environment') === 'sandbox',
            'captureEnabled' => config('zra.capture_enabled') && config('zra.environment') === 'sandbox',
            'submissionEnabled' => $this->submissionEnabled(),
        ]);
    }

    public function storeDevice(Request $request)
    {
        $this->authorizeAccess($request, false, true);
        $branch = $this->sandboxBranch();
        $data = $request->validate([
            'branch_id' => ['required', 'integer', Rule::in($branch ? [$branch->id] : []), Rule::unique('zra_devices')->where('environment', 'sandbox')],
            'environment' => 'required|in:sandbox', 'tpin' => ['required', 'regex:/^[0-9]{10}$/D'],
            'bhf_id' => ['required', 'regex:/^[0-9]{3}$/D'], 'serial_number' => 'required|string|max:100',
            'base_url' => 'prohibited', 'url' => 'prohibited', 'state' => 'prohibited',
        ]);
        // Only this allowlist is stored. Initialization is exclusively owned by DeviceSetup.
        DB::table('zra_devices')->insert(collect($data)->only(['branch_id', 'environment', 'tpin', 'bhf_id', 'serial_number'])->all() + [
            'state' => 'uninitialized', 'created_at' => now(), 'updated_at' => now(),
        ]);
        return redirect()->route('zra.setup')->with('success', 'Sandbox device saved as uninitialized.');
    }

    public function initialize(Request $request, int $device, DeviceSetup $setup)
    {
        $this->authorizeAccess($request, false, true);
        $this->sandboxDevice($device);
        return $this->perform(fn () => $setup->initialize($device, $request->user()), 'zra.setup', 'Device initialization confirmed.');
    }

    public function synchronize(Request $request, int $device, string $dataset, DeviceSetup $setup)
    {
        $this->authorizeAccess($request, false, true);
        $this->sandboxDevice($device);
        return $this->perform(fn () => $setup->synchronize($device, $dataset, $request->user()), 'zra.setup', 'Reference data synchronized.');
    }

    private function sandboxDevice(int $device): void
    {
        $branch = $this->sandboxBranch();
        abort_unless($branch && DB::table('zra_devices')->where('id', $device)->where('environment', 'sandbox')->where('branch_id', $branch->id)->exists(), 404);
    }

    private function sandboxBranch(): ?Branch
    {
        return Branch::where('is_archived', 0)->where('name', config('zra.sandbox_branch_name'))->first(['id', 'name']);
    }

    public function reconcile(Request $request, int $submission)
    {
        return $this->submissionAction($request, $submission, 'reconcile');
    }

    public function retry(Request $request, int $submission)
    {
        return $this->submissionAction($request, $submission, 'retry');
    }

    private function submissionAction(Request $request, int $submission, string $action)
    {
        $this->authorizeAccess($request, true);
        abort_unless($this->scoped($request, 'zra_documents')->join('zra_submissions', 'zra_submissions.document_id', '=', 'zra_documents.id')->where('zra_submissions.id', $submission)->exists(), 404);
        return $this->perform(fn () => app(SubmissionWorkflow::class)->{$action}($submission, $request->user()), 'zra.index', 'Submission status updated. Review the current status below.');
    }

    private function document(Request $request, int $id): object
    {
        $document = $this->scoped($request, 'zra_documents')->where('id', $id)->first();
        abort_unless($document, 404);
        return $document;
    }

    public function show(Request $request, int $document, FiscalPreparation $preparation)
    {
        $this->authorizeAccess($request);
        $record = $this->document($request, $document);
        try {
            $snapshot = $preparation->snapshot($record);
        } catch (DomainException $error) {
            $snapshot = null;
        }
        $lines = collect($snapshot['items'] ?? [])->map(fn ($line) => [
            'id' => $line['original_item_id'] ?? $line['id'], 'description' => $line['description'],
            'total_minor' => $line['total_minor'], 'tax_minor' => $line['tax_minor'],
        ])->all();
        // Do not pass encrypted fields, fingerprints, keys, or the raw snapshot to a view.
        $safeDocument = (object) collect((array) $record)->only(['id', 'invoice_id', 'kind', 'state', 'environment', 'currency', 'total_minor', 'sdc_id', 'receipt_number', 'created_at'])->all();
        $sandboxBranch = $this->sandboxBranch();
        $device = (int) $record->branch_id === $sandboxBranch?->id
            ? DB::table('zra_devices')->where('branch_id', $record->branch_id)->where('environment', 'sandbox')->where('state', 'initialized')->first(['id'])
            : null;
        $choices = null;
        if ($device) {
            try { $choices = app(\Modules\Zra\Http\Support\MappingChoices::class)->forDevice((int) $device->id); }
            catch (DomainException $e) { /* The page explains that synchronization is required. */ }
        }
        $canOperate = $this->access->isTopAdmin($request->user()) || $request->user()->can('manage-zra-documents');
        $canApprove = $canOperate && ($record->kind !== 'credit_note' || $this->access->isTopAdmin($request->user()) || $request->user()->can('approve-zra-credit-notes'));
        $submission = DB::table('zra_submissions')->where('document_id', $record->id)->first(['id', 'state', 'attempts']);
        $evidence = DB::table('zra_submission_evidence as evidence')
            ->join('zra_submissions as submission', 'submission.id', '=', 'evidence.submission_id')
            ->leftJoin('users as actor', 'actor.id', '=', 'evidence.actor_id')
            ->where('submission.document_id', $record->id)->orderByDesc('evidence.id')
            ->paginate(25, ['evidence.id','evidence.operation','evidence.outcome','evidence.attempt',
                'evidence.http_status','evidence.result_code','evidence.message','evidence.started_at','evidence.finished_at',
                'evidence.request_hash','actor.name as actor_name'], 'history_page');
        foreach ($evidence as $entry) {
            $entry->endpoint_path = match ($entry->operation) {
                'send' => VsdcClient::pathFor('sales'),
                'lookup' => VsdcClient::pathFor('invoice'),
                default => null,
            };
        }
        return view('zra::show', ['document' => $safeDocument, 'lines' => $lines, 'device' => $device,
            'evidence' => $evidence, 'submission' => $submission, 'snapshotAvailable' => $snapshot !== null,
            'choices' => $choices, 'canOperate' => $canOperate, 'canApprove' => $canApprove,
            'submissionEnabled' => $this->submissionEnabled(),
            'requestKey' => (string) Str::uuid()]);
    }

    private function submissionEnabled(): bool
    {
        return config('zra.enabled') && config('zra.submissions_enabled') && config('zra.environment') === 'sandbox';
    }

    public function enqueue(Request $request, int $document)
    {
        $this->authorizeAccess($request, true);
        $record = $this->document($request, $document);
        if ($record->kind === 'credit_note') abort_unless($this->access->isTopAdmin($request->user()) || $request->user()->can('approve-zra-credit-notes'), 403);
        $data = $request->validate([
            'device_id' => 'required|integer|min:1', 'pmtTyCd' => 'required|string|max:5',
            'lpoNumber' => 'nullable|string|max:50', 'rfdRsnCd' => 'nullable|string|max:5',
            'items' => 'required|array|min:1|max:100', 'items.*' => 'required|array',
            'items.*.itemCd' => 'required|string|max:100', 'items.*.itemClsCd' => 'required|string|max:10',
            'items.*.pkgUnitCd' => 'required|string|max:5', 'items.*.qtyUnitCd' => 'required|string|max:5',
            'items.*.vatCatCd' => 'required|in:A,C2,C3,D,E,TOT', 'items.*.registeredService' => 'required|accepted',
            'items.*.creditQty' => ['nullable', 'regex:/^[0-9]+(?:\.[0-9]{1,2})?$/D'],
        ]);
        $this->sandboxDevice((int) $data['device_id']);
        abort_unless(DB::table('zra_devices')->where('id', $data['device_id'])->where('branch_id', $record->branch_id)->where('environment', 'sandbox')->exists(), 404);
        $options = collect($data)->only(['pmtTyCd', 'lpoNumber', 'rfdRsnCd'])->filter(fn ($value) => $value !== null)->all();
        foreach ($data['items'] as $id => $mapping) {
            $options['items'][$id] = collect($mapping)->only(['itemCd', 'itemClsCd', 'pkgUnitCd', 'qtyUnitCd', 'vatCatCd', 'creditQty'])->filter(fn ($value) => $value !== null)->all() + ['registeredService' => true];
        }
        return $this->perform(fn () => app(SubmissionWorkflow::class)->enqueue($document, (int) $data['device_id'], $options, $request->user()), 'zra.index', 'Sandbox submission queued. Acceptance is pending; billing is unchanged.');
    }

    public function credit(Request $request, int $document, FiscalPreparation $preparation)
    {
        $this->authorizeAccess($request, true);
        $this->document($request, $document);
        $data = $request->validate(['line_amounts' => 'required|array|min:1|max:100', 'line_amounts.*' => ['nullable', 'regex:/^(0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D'], 'reason' => 'required|string|min:5|max:1000', 'request_key' => 'required|uuid']);
        $amounts = [];
        foreach ($data['line_amounts'] as $id => $amount) {
            if ($amount === null) continue;
            try { $minor = \Modules\Billing\Services\InvoiceAmounts::decimal($amount); }
            catch (DomainException $error) { throw ValidationException::withMessages(['line_amounts.'.$id => 'Enter an amount within the supported limit with no more than two decimal places.']); }
            if ($minor > 0) $amounts[$id] = $minor;
        }
        return $this->perform(fn () => $preparation->credit($document, $amounts, $data['reason'], $data['request_key'], $request->user()), 'zra.index', 'Credit draft prepared. No billing balance has changed.');
    }

    public function cancelCredit(Request $request, int $document, FiscalPreparation $preparation)
    {
        $this->authorizeAccess($request, true);
        $this->document($request, $document);
        return $this->perform(fn () => $preparation->cancelCredit($document, $request->user()), 'zra.index', 'Credit draft cancelled.');
    }

    private function perform(callable $operation, string $route, string $message)
    {
        try {
            $operation();
        } catch (DomainException $error) {
            // Service errors may contain transport details; never reflect payloads or credentials.
            throw ValidationException::withMessages(['zra' => 'The operation could not be completed. Check the record status and setup; contact your administrator if it needs reconciliation.']);
        }
        return redirect()->route($route)->with('success', $message);
    }
}
