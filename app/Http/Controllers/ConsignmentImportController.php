<?php

namespace App\Http\Controllers;

use App\Models\Consignment;
use App\Models\ConsignmentImportBatch;
use App\Models\ConsignmentImportRow;
use App\Models\User;
use App\Services\ConsignmentCustomerMatcher;
use App\Services\ImportCustomerSelection;
use App\Services\PendingParcelContact;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\Package;
use Modules\Cargo\Entities\PackageShipment;
use Modules\Cargo\Entities\Shipment;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class ConsignmentImportController extends Controller
{
    private ?ConsignmentCustomerMatcher $customerMatcher = null;

    private const CONSIGNMENT_STATUSES = ['pending', 'dispatched', 'in_transit', 'delivered', 'canceled'];

    private const FIELDS = [
        'hawb_number' => ['label' => 'HAWB / parcel code', 'required' => true, 'aliases' => ['hawb','hawb no','hawb number','hbl','hb l','h b l','parcel code','shipment code','tracking number']],
        'consignee_name' => ['label' => 'Consignee name', 'required' => true, 'aliases' => ['consignee','consignee name','consignee name address','receiver','receiver name','customer name','mark']],
        'phone' => ['label' => 'Customer phone number', 'required' => false, 'aliases' => ['phone','phone number','mobile','mobile number','telephone','tel','customer phone']],
        'destination' => ['label' => 'Destination', 'required' => false, 'aliases' => ['destination','delivery destination','dest port','destination port','city']],
        'weight' => ['label' => 'Weight', 'required' => false, 'aliases' => ['weight','weight kgs','weight kg','gross weight','g w kgs','g w kg','kg','kgs']],
        'pieces' => ['label' => 'Number of pieces', 'required' => false, 'aliases' => ['pieces','piece','qty','quantity','no of pieces','no of pkg','number of packages']],
        'description' => ['label' => 'Goods description', 'required' => false, 'aliases' => ['description','description of goods','goods','contents','item description']],
        'amount' => ['label' => 'Shipping amount', 'required' => false, 'aliases' => ['amount','bill','shipping cost','cost','charge']],
        'mawb_num' => ['label' => 'MAWB number', 'required' => false, 'aliases' => ['mawb','mawb no','mawb number']],
    ];

    public function upload(Request $request)
    {
        $this->authorizeImport();
        $request->validateWithBag('consignmentImport', [
            'shipment_type' => ['required', 'in:air,sea'],
            'consignment_status' => ['required', Rule::in(self::CONSIGNMENT_STATUSES)],
            'consignment_date' => ['required', 'date'],
            'excel_file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);
        $file = $request->file('excel_file');
        $uuid = (string) Str::uuid();
        $path = null;
        $batch = null;
        try {
            $path = $file->storeAs('consignment-imports/'.$uuid, 'source.'.$file->getClientOriginalExtension(), 'local');
            if (!$path) {
                throw new \RuntimeException('The uploaded consignment workbook could not be stored.');
            }
            $book = $this->loadSpreadsheet(Storage::disk('local')->path($path));
            $batch = ConsignmentImportBatch::create([
                'uuid' => $uuid, 'created_by' => $request->user()->id, 'original_filename' => $file->getClientOriginalName(),
                'storage_path' => $path, 'shipment_type' => $request->shipment_type,
                'consignment_status' => $request->consignment_status,
                'consignment_date' => $request->consignment_date,
            ]);
            $firstSheet = null;
            foreach ($book->getWorksheetIterator() as $sheet) {
                $firstSheet ??= $sheet->getTitle();
                $rows = app(\App\Services\ConsignmentWorksheetReader::class)->rows($sheet);
                $insert = [];
                foreach ($rows as $number => $values) {
                    $insert[] = ['batch_id' => $batch->id, 'sheet_name' => $sheet->getTitle(), 'spreadsheet_row' => $number,
                        'raw_values' => json_encode($values), 'created_at' => now(), 'updated_at' => now()];
                }
                foreach (array_chunk($insert, 500) as $chunk) ConsignmentImportRow::insert($chunk);
            }
            $batch->update(['selected_sheet' => $firstSheet, 'header_row' => $this->guessHeaderRow($batch, $firstSheet), 'data_start_row' => 2,
                'consignment_code' => $this->guessConsignmentCode($batch, $firstSheet)]);
            $this->syncTargetConsignment($batch);
            $batch->update(['data_start_row' => $batch->header_row + 1, 'mappings' => $this->suggestMappings($batch)]);
            $this->validateRows($batch->fresh());
            return redirect()->route('consignment.import.preview', $batch->uuid);
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            if ($batch) {
                $batch->rows()->delete();
                $batch->delete();
            }
            report($e);
            return back()->withInput()->withErrors([
                'excel_file' => 'The spreadsheet could not be prepared for preview. Please check the file and upload it again.',
            ], 'consignmentImport');
        }
    }

    /**
     * Load workbooks that use root-relative ZIP member paths while open_basedir
     * is enabled. PhpSpreadsheet probes those member names with file_exists(),
     * which raises a warning even though it subsequently reads them from the
     * workbook archive. Keep open_basedir active and suppress only that probe.
     */
    private function loadSpreadsheet(string $path): Spreadsheet
    {
        $previousHandler = null;
        $previousHandler = set_error_handler(function ($severity, $message, $file, $line) use (&$previousHandler) {
            $isSpreadsheetArchiveProbe = $severity === E_WARNING
                && strpos($message, 'file_exists(): open_basedir restriction in effect.') === 0
                && substr(str_replace('\\', '/', $file), -31) === '/PhpSpreadsheet/Shared/File.php';

            if ($isSpreadsheetArchiveProbe) {
                return true;
            }

            return $previousHandler
                ? $previousHandler($severity, $message, $file, $line)
                : false;
        });

        try {
            return IOFactory::load($path);
        } finally {
            restore_error_handler();
        }
    }

    public function preview(Request $request, string $uuid)
    {
        $batch = $this->batch($uuid);
        if ($batch->status !== 'completed') {
            $this->validateRows($batch);
            $batch->refresh();
        }
        return view('cargo::adminLte.pages.consignments.import-preview', $this->previewData($batch));
    }

    public function searchCustomers(Request $request, string $uuid)
    {
        $batch = $this->batch($uuid);
        abort_if($batch->status === 'completed', 409, 'This import is already completed.');
        $request->validate(['q' => 'required|string|min:2|max:100']);
        $term = trim($request->input('q'));
        $phoneMatches = (new ConsignmentCustomerMatcher())->candidateIds($term);
        $query = Client::query()->where('is_archived', 0)->whereIn('user_id', User::select('id'));
        $query->where(function ($query) use ($term, $phoneMatches) {
            if ($phoneMatches) $query->orWhereIn('id', $phoneMatches);
            foreach (['name', 'email', 'responsible_mobile', 'secondary_mobile'] as $field) {
                $query->orWhere($field, 'like', '%'.addcslashes($term, '%_\\').'%');
            }
            if (ctype_digit($term)) $query->orWhere('id', (int) $term);
            $query->orWhereIn('user_id', User::where(function ($users) use ($term) {
                $users->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')
                    ->orWhere('email', 'like', '%'.addcslashes($term, '%_\\').'%');
                if ($phone = ConsignmentCustomerMatcher::phone($term)) {
                    $users->orWhere('responsible_mobile', $phone)->orWhere('responsible_mobile', '+'.$phone)
                        ->orWhere('secondary_mobile', $phone)->orWhere('secondary_mobile', '+'.$phone);
                }
            })->select('id'));
        });
        return response()->json(['customers' => $query->orderBy('name')->limit(25)->get(['id', 'name', 'email', 'responsible_mobile', 'secondary_mobile'])]);
    }

    public function selectCustomer(Request $request, string $uuid, int $rowId)
    {
        $batch = $this->batch($uuid);
        $request->validate(['version' => 'required|integer|min:0', 'customer_id' => 'nullable|integer', 'create' => 'sometimes|boolean',
            'phone' => 'sometimes|nullable|string|max:40', 'phone_2' => 'sometimes|nullable|string|max:40']);
        $lock = Cache::lock('consignment-import-confirm', 300);
        abort_unless($lock->get(), 409, 'An import is being saved. Wait a moment and try again.');
        $contactLocks = [];
        try {
            if ($request->boolean('create')) {
                $numbers = array_unique(array_filter(array_map(fn($field) => ConsignmentCustomerMatcher::phone((string) $request->input($field, '')), ['phone', 'phone_2'])));
                sort($numbers);
                foreach ($numbers as $number) {
                    $contactLock = Cache::lock('portal-register-phone:'.hash('sha256', $number), 300);
                    abort_unless($contactLock->get(), 409, 'This contact is being saved. Wait a moment and try again.');
                    $contactLocks[] = $contactLock;
                }
            }
            return DB::transaction(function () use ($request, $batch, $rowId) {
                $batch = $batch->fresh();
                abort_if($batch->status === 'completed', 409, 'This import is already completed.');
                foreach ([$batch->pickup_branch_id, $batch->destination_branch_id] as $branch) {
                    if ($branch) $this->assertBranchAllowed((int) $branch);
                }
                $row = $batch->rows()->whereKey($rowId)->where('sheet_name', $batch->selected_sheet)
                    ->where('spreadsheet_row', '>=', $batch->data_start_row)->lockForUpdate()->firstOrFail();
                abort_if($this->isSpreadsheetSummaryRow($row->raw_values, $row->mapped_values ?? []), 422, 'Totals rows cannot be assigned to a customer.');
                abort_if((int) $row->customer_selection_version !== (int) $request->version, 409, 'This row was changed elsewhere. Close and reopen the preview before editing it.');
                $code = trim((string) ($row->raw_values[$batch->mappings['hawb_number'] ?? ''] ?? ''));
                if ($code !== '' && Shipment::where('code', $code)->exists()) {
                    throw ValidationException::withMessages(['customer' => 'This parcel already exists and will be skipped. Its customer and payment details cannot be changed through an import.']);
                }
                $selection = app(ImportCustomerSelection::class);
                $client = null;
                if ($request->boolean('create')) {
                    abort_unless($request->user()->can('create-customers'), 403);
                    $data = $request->validate(['first_name' => 'required|string|min:2|max:80', 'last_name' => 'required|string|min:2|max:80',
                        'email' => 'nullable|email|max:191', 'phone' => 'required|string|max:40', 'phone_2' => 'nullable|string|max:40',
                        'contact_name' => 'nullable|string|max:160', 'national_id' => 'nullable|string|max:100', 'address' => 'nullable|string|max:500']);
                    abort_unless($batch->pickup_branch_id, 422, 'Save a pickup branch before adding a customer.');
                    $client = $selection->create($data + ['contact_name' => ''], $batch);
                } elseif ($request->filled('customer_id')) {
                    $client = $selection->customer((int) $request->customer_id);
                }
                if ($client) {
                    $selection->contacts($client);
                    $existing = Shipment::where('code', $row->mapped_values['hawb_number'] ?? '')->first();
                    if ($existing && (int) $existing->client_id !== (int) $client->id) {
                        throw ValidationException::withMessages(['customer' => 'This shipment already belongs to a different customer. Reassignment must be reviewed separately.']);
                    }
                }
                $old = $row->selected_customer_id;
                $row->update(['selected_customer_id' => $client?->id, 'customer_selected_by' => $request->user()->id,
                    'customer_selected_at' => now(), 'customer_source_hash' => $client ? $selection->fingerprint($row, $batch) : null,
                    'customer_selection_version' => (int) $row->customer_selection_version + 1]);
                \App\Models\AuditLog::create(['user_id' => $request->user()->id, 'event' => 'import_customer_selected',
                    'auditable_type' => ConsignmentImportRow::class, 'auditable_id' => $row->id,
                    'description' => 'Import row customer selection updated.', 'old_values' => ['customer_id' => $old],
                    'new_values' => ['customer_id' => $client?->id, 'created' => $request->boolean('create')]]);
                $this->customerMatcher = new ConsignmentCustomerMatcher();
                $this->validateRows($batch);
                $row->refresh();
                $phoneColumn = $batch->mappings['phone'] ?? $batch->mappings['consignee_name'] ?? null;
                $candidates = $this->phoneCandidates((string) ($row->raw_values[$phoneColumn] ?? ''));
                return response()->json(['row' => $row->only(['id', 'status', 'mapped_values', 'validation_errors', 'validation_warnings', 'selected_customer_id', 'customer_selection_version']),
                    'phone_display' => $row->selected_customer_id ? ($row->mapped_values['phone'] ?? '') : ($row->phone_override ?: (count($candidates) === 1 ? $candidates[0] : '')),
                    'phone_2_display' => $row->selected_customer_id ? ($row->mapped_values['phone_2'] ?? '') : ($row->phone_override_2 ?: ''),
                    'summary' => $batch->fresh()->summary]);
            });
        } finally {
            foreach ($contactLocks as $contactLock) $contactLock->release();
            $lock->release();
        }
    }

    public function updatePreview(Request $request, string $uuid)
    {
        $batch = $this->batch($uuid);
        if ($batch->status === 'completed') {
            return $this->completedImportRedirect($batch);
        }
        if ($request->filled('selected_header_row')) {
            $selectedHeaderRow = max(1, (int) $request->input('selected_header_row'));
            $request->merge(['header_row' => $selectedHeaderRow, 'data_start_row' => $selectedHeaderRow + 1]);
        }
        $sheets = $batch->rows()->distinct()->pluck('sheet_name')->all();
        $request->validate([
            'selected_sheet' => ['required', Rule::in($sheets)],
            'header_row' => ['required', 'integer', 'min:1'], 'data_start_row' => ['required', 'integer', 'min:1'],
            'consignment_code' => ['nullable', 'string', 'max:255'],
            'consignment_status' => ['required', Rule::in(self::CONSIGNMENT_STATUSES)],
            'consignment_date' => ['required', 'date'],
            'pickup_branch_id' => ['nullable', 'integer', Rule::in($this->allowedBranches()->pluck('id')->all())],
            'destination_branch_id' => ['nullable', 'integer', Rule::in($this->allowedBranches()->pluck('id')->all())],
            'mapping' => ['array'],
            'phone_override' => ['nullable', 'array'],
            'phone_override.*' => ['nullable', 'string', 'max:100'],
            'phone_override_2' => ['nullable', 'array'],
            'phone_override_2.*' => ['nullable', 'string', 'max:100'],
        ]);
        $requestedMappings=array_filter($request->input('mapping',[]),fn($value)=>$value !== null && $value !== '');
        $fieldsByColumn = [];
        foreach ($requestedMappings as $field => $column) $fieldsByColumn[$column][] = $field;
        foreach ($fieldsByColumn as $mappedFields) {
            sort($mappedFields);
            if (count($mappedFields) > 1 && $mappedFields !== ['consignee_name', 'phone']) {
                throw ValidationException::withMessages(['mapping'=>'A spreadsheet column can only be matched once, except when Consignee name and Customer phone number are combined in the same column.']);
            }
        }
        $headerChanged = $batch->selected_sheet !== $request->selected_sheet || (int) $batch->header_row !== (int) $request->header_row;
        $phoneMappingChanged = ($batch->mappings['phone'] ?? null) !== ($requestedMappings['phone'] ?? null);
        $batchData = $request->only('selected_sheet','header_row','data_start_row','consignment_code','consignment_status','consignment_date','pickup_branch_id','destination_branch_id');
        if ($request->filled('pickup_branch_id') && $request->filled('destination_branch_id')) {
            $pickupBranch = Branch::findOrFail($request->pickup_branch_id);
            $destinationBranch = Branch::findOrFail($request->destination_branch_id);
            $batchData += $this->branchLocationData($pickupBranch, $destinationBranch);
        }
        $batch->update($batchData);
        $this->syncTargetConsignment($batch);
        $mappings = $headerChanged ? $this->suggestMappings($batch->fresh()) : $requestedMappings;
        $batch->update(['mappings' => $mappings]);
        if ($headerChanged || $phoneMappingChanged) {
            $batch->rows()->update(['phone_override' => null, 'phone_override_2' => null]);
        }
        if ($headerChanged) {
            $batch->rows()->where('sheet_name', $batch->selected_sheet)->update(['included' => false]);
            $batch->rows()->where('sheet_name', $batch->selected_sheet)->where('spreadsheet_row', '>=', $batch->data_start_row)->update(['included' => true]);
        }
        if (!$headerChanged && !$phoneMappingChanged) {
            $this->savePhoneOverrides($batch, $request->input('phone_override', []), $request->input('phone_override_2', []));
        }
        $this->validateRows($batch->fresh());
        return redirect()->route('consignment.import.preview', $batch->uuid)->with('success', 'Preview updated. No records have been imported.');
    }

    public function confirm(Request $request, string $uuid)
    {
        $batch = $this->batch($uuid)->fresh();
        if ($batch->status === 'completed') {
            return $this->completedImportRedirect($batch);
        }

        $lock = Cache::lock('consignment-import-confirm', 300);
        if (!$lock->get()) {
            return redirect()->route('consignment.import.preview', $batch->uuid)
                ->with('warning', 'An import is already being processed. Please wait for it to finish and try again.');
        }

        try {
            $batch = $batch->fresh();
            if ($batch->status === 'completed') {
                return $this->completedImportRedirect($batch);
            }

        $request->validate([
            'phone_override' => ['nullable', 'array'],
            'phone_override.*' => ['nullable', 'string', 'max:100'],
            'phone_override_2' => ['nullable', 'array'],
            'phone_override_2.*' => ['nullable', 'string', 'max:100'],
        ]);
        $this->savePhoneOverrides($batch, $request->input('phone_override', []), $request->input('phone_override_2', []));
        $this->validateRows($batch->fresh());
        if ($request->input('action') === 'refresh') {
            return redirect()->route('consignment.import.preview', $batch->uuid)
                ->with('success', 'Phone corrections applied. Review the updated validation before importing.');
        }
        $missingSetup = collect([
            'consignment/container code' => $batch->consignment_code,
            'consignment status' => $batch->consignment_status,
            'consignment date' => $batch->consignment_date,
            'pickup branch' => $batch->pickup_branch_id,
            'destination branch' => $batch->destination_branch_id,
            'pickup branch location' => $batch->from_country_id && $batch->from_state_id,
            'destination branch location' => $batch->to_country_id && $batch->to_state_id,
        ])->filter(fn($value) => !$value)->keys()->all();
        if ($missingSetup) {
            throw ValidationException::withMessages(['import_setup' => 'Complete and save the consignment details before importing. Missing: '.implode(', ', $missingSetup).'.']);
        }
        $this->assertBranchAllowed((int) $batch->pickup_branch_id);
        $this->assertBranchAllowed((int) $batch->destination_branch_id);
        $eligibleRows=$batch->rows()->where('sheet_name', $batch->selected_sheet)->where('status', 'new');
        $eligibleIds=$eligibleRows->pluck('id')->all();
        $selectedIds=array_values(array_intersect($eligibleIds,array_map('intval',array_keys($request->input('included',[])))));
        $eligibleRows->update(['included'=>false]);
        if ($selectedIds) $batch->rows()->whereIn('id',$selectedIds)->update(['included'=>true]);
        $this->validateRows($batch->fresh());
        $invalidSelected = $batch->rows()->where('included', true)->whereIn('status', ['invalid','conflict'])->count();
        if ($invalidSelected > 0) {
            throw ValidationException::withMessages([
                'import_rows' => 'Fix or exclude every invalid and conflicting selected row before confirming.',
            ]);
        }
        $rows = $batch->rows()->where('sheet_name', $batch->selected_sheet)->where('included', true)->where('status', 'new')->get();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'import_rows' => 'There are no valid selected rows to import. Select at least one ready row and try again.',
            ]);
        }
        $first = $rows->first()->mapped_values;
        $consignment = $batch->mode === 'update' ? Consignment::find($batch->target_consignment_id) : null;
        if ($batch->mode === 'update' && !$consignment) {
            throw ValidationException::withMessages([
                'consignment' => 'The existing consignment could not be found. Refresh the preview.',
            ]);
        }
        if ($batch->mode === 'create' && Consignment::where('consignment_code', $batch->consignment_code)->exists()) {
            throw ValidationException::withMessages([
                'consignment' => 'This consignment now exists. Save and refresh the preview to enter update mode.',
            ]);
        }
        $package = Package::query()->orderBy('id')->first();
        if (!$package) {
            throw ValidationException::withMessages([
                'package' => 'No package type is configured. Create a package type before importing.',
            ]);
        }

        $pickupBranch = Branch::findOrFail($batch->pickup_branch_id);
        $destinationBranch = Branch::findOrFail($batch->destination_branch_id);
        $this->customerMatcher = new ConsignmentCustomerMatcher();
        DB::transaction(function () use ($batch, $rows, $first, $package, $pickupBranch, $destinationBranch, $consignment) {
            if (!$consignment) {
                $consignment = Consignment::create(['consignment_code' => $batch->consignment_code, 'name' => 'Imported consignment',
                    'source' => $pickupBranch->name, 'destination' => $destinationBranch->name, 'status' => $batch->consignment_status, 'cargo_type' => $batch->shipment_type,
                    'cargo_date' => $batch->consignment_date, 'mawb_num' => $first['mawb_num'] ?? null]);
            }
            $ids = []; $created = 0; $pending = 0;
            $skipped = $batch->rows()->where('sheet_name', $batch->selected_sheet)->where('status', 'skipped')->count();
            foreach ($rows as $row) {
                $data = $row->mapped_values;
                // Check again under the import lock, before resolving or creating a customer.
                if (Shipment::where('code', $data['hawb_number'])->lockForUpdate()->exists()) {
                    $row->update(['status' => 'skipped', 'included' => false, 'validation_errors' => [],
                        'validation_warnings' => ['hawb_number' => 'Already imported. Shipment and payment details were not changed.']]);
                    $skipped++;
                    continue;
                }
                // Spreadsheet weight cells are frequently blank or contain units (for example, "6.6kg").
                // Both shipment weight columns are numeric and non-nullable, so persist the same normalized value.
                $weight = $this->number($data['weight'] ?? null) ?? 0.0;
                $amount = $this->number($data['amount'] ?? null) ?? 0.0;
                $pieces = $this->number($data['pieces'] ?? null) ?? 1.0;
                $contactPending = !empty($data['_contact_pending']);
                $client = $contactPending ? null : $this->resolveClient($data, $batch);
                $shipmentData = ['consignment_id' => $consignment->id, 'code' => $data['hawb_number'], 'branch_id' => $pickupBranch->id, 'next_destination' => $destinationBranch->name,
                    'client_id' => $client?->id, 'contact_pending' => $contactPending, 'client_phone' => $data['phone'], 'client_phone_2' => $data['phone_2'] ?? null,
                    'reciver_name' => $data['consignee_name'] ?? null, 'reciver_phone' => $data['phone'], 'reciver_phone_2' => $data['phone_2'] ?? null,
                    'reciver_address' => $data['destination'], 'from_country_id' => $batch->from_country_id, 'from_state_id' => $batch->from_state_id,
                    'to_country_id' => $batch->to_country_id, 'to_state_id' => $batch->to_state_id, 'payment_type' => Shipment::POSTPAID,
                    'shipping_cost' => $amount, 'amount_to_be_collected' => $amount,
                    'total_weight' => $weight, 'shipping_date' => $batch->consignment_date->toDateString()];
                $shipment = Shipment::create($shipmentData + ['status_id' => Shipment::PENDING_STATUS, 'type' => Shipment::PICKUP,
                    'client_status' => Shipment::CLIENT_STATUS_CREATED]);
                PackageShipment::create(['package_id' => $package->id, 'shipment_id' => $shipment->id, 'description' => $data['description'] ?? null,
                    'weight' => $weight, 'qty' => $pieces]);
                $created++;
                $row->update(['status' => 'imported', 'shipment_id' => $shipment->id, 'import_action' => 'created',
                    'removed_at' => null, 'removed_by' => null]);
                app(\App\Services\ShipmentImportHistory::class)->record($shipment, $row, $client);
                if ($contactPending) {
                    $pending++;
                    app(\App\Services\AuditLogService::class)->createLog('shipment_contact_pending', $shipment, null, [],
                        ['tracking' => $shipment->code, 'source_row_id' => $row->id], 'Parcel registered with contact pending.');
                }
                $ids[] = $shipment->id;
            }
            if ($pending) $consignment->touch();
            $batch->update(['status' => 'completed', 'confirmed_at' => now(), 'result' => ['consignment_id' => $consignment->id,
                'shipment_ids' => $ids, 'imported' => count($ids), 'created' => $created, 'updated' => 0, 'unchanged' => 0,
                'skipped' => $skipped, 'contact_pending' => $pending]]);
        });
        $result = $batch->fresh()->result;
        return redirect()->route('consignment.import.preview', $batch->uuid)->with('success', 'Import completed: '.$result['created'].' added, '.$result['skipped'].' existing parcels skipped. Existing shipment and payment details were not changed.');
        } finally {
            $lock->release();
        }
    }

    public function removeImportedRows(Request $request, string $uuid)
    {
        $batch = $this->batch($uuid)->fresh();
        if ($batch->status !== 'completed') {
            throw ValidationException::withMessages([
                'rows' => 'Rows can only be removed after an import has completed.',
            ]);
        }
        $request->validate(['rows' => ['required', 'array', 'min:1'], 'rows.*' => ['accepted']]);

        $requestedIds = array_values(array_unique(array_map('intval', array_keys($request->input('rows', [])))));
        $rows = $batch->rows()->whereIn('id', $requestedIds)->where('status', '!=', 'removed')->get();
        if ($rows->count() !== count($requestedIds) || $rows->contains(fn($row) => $row->import_action !== 'created' || !$row->shipment_id)) {
            throw ValidationException::withMessages(['rows' => 'Only shipments newly created by this exact import can be removed here. Updated and pre-existing shipments are protected.']);
        }

        $consignmentId = (int) ($batch->result['consignment_id'] ?? 0);
        $shipments = Shipment::whereIn('id', $rows->pluck('shipment_id'))->get()->keyBy('id');
        $blocked = [];
        foreach ($rows as $row) {
            $shipment = $shipments->get($row->shipment_id);
            if (!$shipment || (int) $shipment->consignment_id !== $consignmentId || $this->shipmentHasOperationalActivity($shipment, $batch)) {
                $blocked[] = $row->mapped_values['hawb_number'] ?? 'Spreadsheet row '.$row->spreadsheet_row;
            }
        }
        if ($blocked) {
            throw ValidationException::withMessages(['rows' => 'These shipments were not removed because they are missing or already have later activity: '.implode(', ', $blocked).'.']);
        }

        DB::transaction(function () use ($batch, $rows, $shipments) {
            foreach ($rows as $row) {
                $shipment = $shipments->get($row->shipment_id);
                PackageShipment::where('shipment_id', $shipment->id)->delete();
                $shipment->delete();
                $row->update(['status' => 'removed', 'included' => false, 'removed_at' => now(), 'removed_by' => auth()->id()]);
            }

            $result = $batch->result ?: [];
            $removedShipmentIds = $rows->pluck('shipment_id')->map(fn($id) => (int) $id)->all();
            $result['shipment_ids'] = array_values(array_diff(array_map('intval', $result['shipment_ids'] ?? []), $removedShipmentIds));
            $result['imported'] = max(0, (int) ($result['imported'] ?? 0) - count($removedShipmentIds));
            $result['created'] = max(0, (int) ($result['created'] ?? 0) - count($removedShipmentIds));
            $result['removed'] = (int) ($result['removed'] ?? 0) + count($removedShipmentIds);
            $batch->update(['result' => $result]);
        });

        return redirect()->route('consignment.import.preview', $batch->uuid)
            ->with('success', $rows->count().' wrongly imported row(s) removed. The customer profiles were retained.');
    }

    public function pendingContacts(string $uuid, PendingParcelContact $contacts)
    {
        $batch = $this->batch($uuid);
        $consignment = $this->pendingContactsTarget($batch);
        abort_unless($consignment, 422, 'Save the import setup for an existing consignment first.');
        $pickup = $this->pendingWorkbookPickup($batch, $consignment, $contacts);
        abort_unless($pickup, 403, 'You cannot register contact-pending parcels for this pickup branch.');
        $destination = Branch::where('is_archived', 0)->findOrFail($batch->destination_branch_id);

        if ($batch->status === 'preview') {
            $this->validateRows($batch);
        }
        $rows = $batch->rows()->where('sheet_name', $batch->selected_sheet)
            ->where('spreadsheet_row', '>=', $batch->header_row)->orderBy('spreadsheet_row')->get();
        $header = $rows->firstWhere('spreadsheet_row', $batch->header_row)?->raw_values ?? [];
        $markColumn = array_search('mark', array_map(fn ($value) => strtolower(trim((string) $value)), $header), true);
        $descriptionColumn = $batch->mappings['description'] ?? null;
        if (! $descriptionColumn) {
            foreach ($header as $column => $label) {
                if (in_array($this->normalise(str_replace('0', 'o', $label ?? '')), ['description', 'description of goods'], true)) {
                    $descriptionColumn = $column;
                    break;
                }
            }
        }
        $eligible = $this->unregisteredPendingRows($batch, $rows, $contacts);

        $added = DB::transaction(function () use ($eligible, $contacts, $consignment, $batch, $pickup, $destination, $markColumn, $descriptionColumn) {
            $batch = ConsignmentImportBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $shipmentIds = [];
            foreach ($eligible as $row) {
                $data = $row->mapped_values;
                $shipmentIds[] = $contacts->register($consignment, [
                    'code' => $data['hawb_number'],
                    'name' => ($batch->mappings['consignee_name'] ?? null) === $markColumn
                        ? null : (($data['consignee_name'] ?? null) ?: null),
                    'mark' => $markColumn === false ? null : ($row->raw_values[$markColumn] ?? null),
                    'branch_id' => $pickup->id,
                    'next_destination' => $destination->name,
                    'address' => $data['destination'],
                    'from_country_id' => $batch->from_country_id,
                    'from_state_id' => $batch->from_state_id,
                    'to_country_id' => $batch->to_country_id,
                    'to_state_id' => $batch->to_state_id,
                    'shipping_date' => $batch->consignment_date->toDateString(),
                    'weight' => $this->number($data['weight'] ?? null) ?? 0,
                    'amount' => $this->number($data['amount'] ?? null) ?? 0,
                    'pieces' => (int) ($this->number($data['pieces'] ?? null) ?? 1),
                    'description' => $descriptionColumn ? ($row->raw_values[$descriptionColumn] ?? null) : null,
                ], $row)->id;
            }
            if ($batch->status === 'completed' && $shipmentIds) {
                $result = $batch->result;
                $newIds = array_diff($shipmentIds, $result['shipment_ids'] ?? []);
                $result['shipment_ids'] = array_values(array_unique(array_merge($result['shipment_ids'] ?? [], $shipmentIds)));
                foreach (['imported', 'created', 'contact_pending'] as $key) {
                    $result[$key] = (int) ($result[$key] ?? 0) + count($newIds);
                }
                $batch->update(['result' => $result]);

                return count($newIds);
            }
            return count($shipmentIds);
        });

        return redirect()->route('consignments.pending-parcels', $consignment)
            ->with('success', $added.' workbook parcels registered with contact pending.');
    }

    private function pendingWorkbookPickup(ConsignmentImportBatch $batch, Consignment $consignment, PendingParcelContact $contacts): ?Branch
    {
        $branch = $contacts->accessibleBranches(auth()->user(), $consignment)->find($batch->pickup_branch_id);
        if ($branch || $batch->status !== 'completed') return $branch;

        // The same operator may complete the workbook at its previously authorized pickup branch.
        return $consignment->shipments()->where('branch_id', $batch->pickup_branch_id)
            ->whereIn('shipments.id', $batch->result['shipment_ids'] ?? [])->exists()
            ? Branch::where('is_archived', 0)->find($batch->pickup_branch_id) : null;
    }

    private function unregisteredPendingRows(ConsignmentImportBatch $batch, $rows, PendingParcelContact $contacts)
    {
        $eligible = $contacts->eligibleWorkbookRows($batch, $rows);
        $existing = Shipment::whereIn('code', $eligible->pluck('mapped_values.hawb_number'))->pluck('code')
            ->map(fn ($code) => strtoupper($code))->flip();

        return $eligible->reject(fn ($row) => $existing->has(strtoupper($row->mapped_values['hawb_number'])));
    }

    private function pendingContactsTarget(ConsignmentImportBatch $batch): ?Consignment
    {
        $id = $batch->result['consignment_id'] ?? $batch->target_consignment_id;
        if (! $id || ! in_array($batch->status, ['preview', 'completed'], true)
            || ! $batch->pickup_branch_id || ! $batch->destination_branch_id || ! $batch->consignment_date) {
            return null;
        }

        return Consignment::where('consignment_code', $batch->consignment_code)->find($id);
    }

    private function batch(string $uuid): ConsignmentImportBatch
    {
        $this->authorizeImport();
        return ConsignmentImportBatch::where('uuid', $uuid)->where('created_by', auth()->id())->firstOrFail();
    }
    private function completedImportRedirect(ConsignmentImportBatch $batch)
    {
        $result = $batch->result ?: [];
        return redirect()->route('consignment.import.preview', $batch->uuid)->with(
            'success',
            'This import was already completed successfully: '.(int) ($result['created'] ?? 0).' added, '
                .(int) ($result['updated'] ?? 0).' updated and '.(int) ($result['unchanged'] ?? 0).' unchanged. Nothing was imported twice.'
        );
    }
    private function authorizeImport(): void { abort_unless(auth()->check() && auth()->user()->can('import-consignments'), 403); }
    private function allowedBranches() { return Branch::where('is_archived', 0)->orderBy('name')->get(); }
    private function assertBranchAllowed(int $id): void { abort_unless($this->allowedBranches()->contains('id', $id), 403, 'You cannot import into that branch.'); }
    private function previewData(ConsignmentImportBatch $batch): array
    {
        $this->assertBranchIfSelected($batch);
        $rows = $batch->rows()->where('sheet_name', $batch->selected_sheet)->orderBy('spreadsheet_row')->limit(1000)->get();
        $header = optional($rows->firstWhere('spreadsheet_row', $batch->header_row))->raw_values ?? [];
        $targetConsignment = $batch->target_consignment_id ? Consignment::withCount('shipments')->find($batch->target_consignment_id) : null;
        $phoneColumn = $batch->mappings['phone'] ?? $batch->mappings['consignee_name'] ?? null;
        $phoneCandidates = $rows->mapWithKeys(function (ConsignmentImportRow $row) use ($phoneColumn) {
            $rawPhone = $phoneColumn ? (string) ($row->raw_values[$phoneColumn] ?? '') : '';
            return [$row->id => $this->phoneCandidates($rawPhone)];
        });
        $contacts = app(PendingParcelContact::class);
        $pendingTarget = $this->pendingContactsTarget($batch);
        $pendingCount = $pendingTarget && $this->pendingWorkbookPickup($batch, $pendingTarget, $contacts)
            ? $this->unregisteredPendingRows($batch, $rows, $contacts)->count() : 0;
        $sheetRows = $batch->rows()->where('sheet_name', $batch->selected_sheet);
        $invalidCount = (clone $sheetRows)->where('status', 'invalid')->count();
        $registeredPendingCount = (clone $sheetRows)->where('status', 'imported')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('audit_logs')
                ->whereColumn('audit_logs.auditable_id', 'consignment_import_rows.shipment_id')
                ->where('audit_logs.auditable_type', Shipment::class)
                ->where('audit_logs.event', 'shipment_contact_pending'))
            ->count();
        return compact('batch','rows','header','targetConsignment','phoneCandidates','pendingCount','invalidCount','registeredPendingCount') + ['fields' => self::FIELDS, 'sheets' => $batch->rows()->distinct()->pluck('sheet_name'), 'branches' => $this->allowedBranches()];
    }
    private function assertBranchIfSelected(ConsignmentImportBatch $batch): void { if ($batch->branch_id) $this->assertBranchAllowed((int)$batch->branch_id); }
    private function guessHeaderRow(ConsignmentImportBatch $batch, string $sheet): int
    {
        $best = 1; $score = -1;
        foreach ($batch->rows()->where('sheet_name', $sheet)->orderBy('spreadsheet_row')->limit(30)->get() as $row) { $s = count(array_intersect($this->normaliseAll($row->raw_values), $this->aliases())); if ($s > $score) { $score = $s; $best = $row->spreadsheet_row; } }
        return $best;
    }
    private function suggestMappings(ConsignmentImportBatch $batch): array
    {
        $raw = optional($batch->rows()->where('sheet_name', $batch->selected_sheet)->where('spreadsheet_row', $batch->header_row)->first())->raw_values ?? [];
        $map=[]; $used=[];
        foreach (self::FIELDS as $field => $def) {
            foreach ($raw as $column => $heading) {
                if (isset($used[$column])) continue;
                if (in_array($this->normalise($heading), array_merge([$this->normalise($def['label'])], $def['aliases']), true)) {
                    $map[$field]=$column; $used[$column]=true; break;
                }
            }
        }
        if (empty($map['phone']) && ($phoneColumn = $this->guessPhoneColumn($batch, []))) $map['phone']=$phoneColumn;
        return $map;
    }
    private function validateRows(ConsignmentImportBatch $batch): void
    {
        $mappings = $batch->mappings ?: []; $seen=[];
        $counts=['detected'=>0,'new'=>0,'update'=>0,'unchanged'=>0,'skipped'=>0,'invalid'=>0,'conflict'=>0,'selected'=>0,'contact_pending'=>0];
        $rows = $batch->rows()->where('sheet_name',$batch->selected_sheet)->where('spreadsheet_row','>=',$batch->data_start_row)->get();
        foreach ($rows as $row) {
            if ($row->status === 'imported' && $row->shipment_id) {
                $counts['detected']++;
                $counts['skipped']++;
                continue;
            }

            $mapped=[]; foreach (array_intersect_key($mappings, self::FIELDS) as $field=>$column) $mapped[$field]=trim((string)($row->raw_values[$column] ?? ''));
            if (!array_filter($mapped, fn($v) => $v !== '')) { $row->update(['included'=>false,'status'=>'excluded','mapped_values'=>$mapped,'validation_errors'=>[],'validation_warnings'=>[]]); continue; }
            $phone = $mapped['phone'] ?? '';
            if (PendingParcelContact::isMissingPhone($phone) && !empty($mapped['consignee_name'])) {
                $combined = $mapped['consignee_name'];
                if ($this->phoneCandidates($combined)) $phone = $combined;
            } elseif (($mappings['phone'] ?? null) === ($mappings['consignee_name'] ?? null) && !preg_match('/\d/', $phone)) {
                $phone = '';
            }
            $mapped['phone'] = PendingParcelContact::isMissingPhone($phone) ? null : $phone;
            if (!empty($mapped['consignee_name'])) {
                $mapped['consignee_name'] = $this->consigneeName($mapped['consignee_name']);
            }
            if ($this->isSpreadsheetSummaryRow($row->raw_values, $mapped)) {
                $row->update(['included'=>false,'status'=>'invalid','mapped_values'=>$mapped,
                    'validation_errors'=>['row'=>'Totals and summary rows cannot be imported. Untick and correct the source file if this is a real shipment.'],
                    'validation_warnings'=>[]]);
                $counts['detected']++; $counts['invalid']++;
                continue;
            }
            if (empty($mapped['destination'])) $mapped['destination'] = $batch->default_destination ?? '';
            $counts['detected']++; $errors=[]; $warnings=[];
            $existing = !empty($mapped['hawb_number']) ? Shipment::where('code', $mapped['hawb_number'])->first() : null;
            if ($existing) {
                $sameConsignment = $batch->target_consignment_id && (int) $existing->consignment_id === (int) $batch->target_consignment_id;
                $status = $sameConsignment ? 'skipped' : 'conflict';
                $row->update(['included' => false, 'status' => $status, 'mapped_values' => $mapped, 'validation_errors' => [],
                    'validation_warnings' => ['hawb_number' => $sameConsignment
                        ? 'Already imported. Shipment and payment details will not be changed.'
                        : 'This parcel code already exists in another consignment and cannot be imported again.']]);
                $counts[$status]++;
                continue;
            }
            if ($row->selected_customer_id) {
                try {
                    $mapped = app(ImportCustomerSelection::class)->apply($mapped, $row, $batch);
                    $warnings['customer'] = 'Confirmed customer: '.$mapped['consignee_name'].' (profile #'.$mapped['_selected_customer_id'].'). Saved account contacts will be used.';
                } catch (ValidationException $exception) {
                    $errors['customer'] = $exception->errors()['customer'][0];
                }
            }
            $contactPending = !$row->selected_customer_id && $mapped['phone'] === null && !$row->phone_override;
            if (empty($mapped['hawb_number'])) $errors['hawb_number'] = 'HAWB / parcel code is required.';
            if (!$contactPending && empty($mapped['consignee_name'])) $errors['consignee_name'] = 'Consignee name is required.';
            if ($contactPending && $row->phone_override_2) $errors['phone'] = 'Choose a primary number before entering a second number.';
            if (empty($mapped['destination'])) $errors['destination'] = 'Map a destination column or enter one destination for the whole file.';
            if (!$row->selected_customer_id && (!empty($mapped['phone']) || !empty($row->phone_override))) {
                $phoneCandidates = $this->phoneCandidates((string) ($mapped['phone'] ?? ''));
                $mapped['phone'] = $row->phone_override
                    ? $this->phone($row->phone_override)
                    : ($phoneCandidates[0] ?? $this->phone((string) ($mapped['phone'] ?? '')));
                $mapped['phone_2'] = $row->phone_override_2 ? $this->phone($row->phone_override_2) : null;
                if (!preg_match('/^\d{7,15}$/',$mapped['phone'])) {
                    $errors['phone']='Enter a valid phone number (7–15 digits).';
                } else {
                    if (!$row->phone_override && count($phoneCandidates) > 1) {
                        $errors['phone'] = 'More than one phone number was found. Choose the correct number for this consignee.';
                    }
                    if (empty($errors['phone'])) {
                        if ($mapped['phone_2'] && !preg_match('/^\d{7,15}$/', $mapped['phone_2'])) {
                            $errors['phone_2'] = 'Enter a valid second phone number (7–15 digits).';
                        } elseif ($mapped['phone_2'] && $this->phonesMatch($mapped['phone'], $mapped['phone_2'])) {
                            $errors['phone_2'] = 'Phone number 2 must be different from the primary phone number.';
                        }
                    }
                    if (empty($errors['phone']) && empty($errors['phone_2'])) {
                        try {
                            $client=$this->findClientForImport($mapped['phone'], $mapped['consignee_name'] ?? '', $mapped['phone_2']);
                            $warnings['customer']=$client
                                ? 'Matched by phone: '.$client->name.' (profile #'.$client->id.'). The consignee name from the file will be kept; the shipment will appear in this account.'
                                : 'A new customer profile will be created when you confirm the import.';
                        } catch (ValidationException $exception) {
                            $errors['customer']=$exception->errors()['customer'][0];
                        }
                        if ($mapped['phone_2']) $warnings['phone_2']='Both confirmed phone numbers will be saved on this shipment.';
                    }
                }
            }
            if (!empty($mapped['hawb_number']) && !preg_match('/^[A-Za-z0-9]+(?:[-\/]?[A-Za-z0-9]+)*$/', $mapped['hawb_number'])) $errors['hawb_number']='Parcel code contains invalid characters.';
            if (!empty($mapped['weight']) && $this->number($mapped['weight']) === null) $errors['weight']='Weight must be a number.';
            if (!empty($mapped['pieces']) && (!ctype_digit($mapped['pieces']) || (int)$mapped['pieces'] < 1)) $errors['pieces']='Pieces must be a whole number.';
            $status = $errors ? 'invalid' : 'new';
            $codeKey = strtoupper($mapped['hawb_number'] ?? '');
            if (!$errors && isset($seen[$codeKey])) {
                $status='conflict'; $warnings['hawb_number']='This parcel code appears more than once in this file.';
            }
            if ($status === 'new' && $contactPending) {
                $mapped['_contact_pending'] = true;
                $warnings['phone'] = 'Contact pending. Add verified customer details before collection.';
                $counts['contact_pending']++;
            }
            if ($codeKey !== '') $seen[$codeKey] = true;
            $row->update(['mapped_values'=>$mapped,'validation_errors'=>$errors,'validation_warnings'=>$warnings,'status'=>$status]);
            if (in_array($status,['invalid','conflict'],true)) $row->update(['included'=>false]);
            $counts[$status]++; if ($row->included && in_array($status,['new','update','unchanged'])) $counts['selected']++;
        }
        $batch->update(['summary'=>$counts]);
    }

    private function isSpreadsheetSummaryRow(array $rawValues, array $mapped): bool
    {
        $labels = array_filter([
            $this->normalise($mapped['hawb_number'] ?? ''),
            $this->normalise(collect($rawValues)->first(fn($value) => trim((string) $value) !== '') ?? ''),
        ]);
        return collect($labels)->contains(fn($label) => (bool) preg_match('/^(grand )?(sub )?totals?$/', $label));
    }

    private function shipmentHasOperationalActivity(Shipment $shipment, ConsignmentImportBatch $batch): bool
    {
        if ((int) $shipment->status_id !== (int) Shipment::PENDING_STATUS) return true;
        if ($batch->confirmed_at && $shipment->updated_at && $shipment->updated_at->gt($batch->confirmed_at->copy()->addSeconds(5))) return true;

        $tables = ['shipment_log','client_shipment_logs','payments','transactions','shipment_mission','transxns',
            'nwc_receipts','shipment_payment_receipts','refund_requests','shipment_charge_lines',
            'customer_portal_returns','customer_portal_pickups'];
        $schema = DB::connection()->getSchemaBuilder();
        foreach ($tables as $table) {
            if ($schema->hasTable($table) && DB::table($table)->where('shipment_id', $shipment->id)->exists()) return true;
        }
        return false;
    }

    private function shipmentChanges(Shipment $shipment, array $data, ConsignmentImportBatch $batch): array
    {
        $client = !empty($data['_selected_customer_id']) ? app(ImportCustomerSelection::class)->customer((int) $data['_selected_customer_id']) : $this->findClientForImport($data['phone'], $data['consignee_name'] ?? '', $data['phone_2'] ?? null);
        $checks = [
            'customer' => [(int) $shipment->client_id, (int) optional($client)->id],
            'phone' => [$this->phone((string) $shipment->client_phone), $data['phone']],
            'phone 2' => [$this->phone((string) $shipment->client_phone_2), $this->phone((string) ($data['phone_2'] ?? ''))],
            'receiver phone' => [$this->phone((string) $shipment->reciver_phone), $data['phone']],
            'receiver phone 2' => [$this->phone((string) $shipment->reciver_phone_2), $this->phone((string) ($data['phone_2'] ?? ''))],
            'consignee' => [trim((string) $shipment->reciver_name), trim((string) $data['consignee_name'])],
            'destination' => [trim((string) $shipment->reciver_address), trim((string) $data['destination'])],
            'amount' => [(float) $shipment->shipping_cost, (float) ($this->number($data['amount'] ?? 0) ?? 0)],
            'weight' => [(float) $shipment->total_weight, (float) ($this->number($data['weight'] ?? 0) ?? 0)],
            'shipping date' => [substr((string) $shipment->shipping_date, 0, 10),
                optional($batch->consignment_date)->format('Y-m-d')],
        ];
        if ($batch->pickup_branch_id && $batch->destination_branch_id) {
            $destinationBranch = Branch::find($batch->destination_branch_id);
            $checks += [
                'pickup branch' => [(int) $shipment->branch_id, (int) $batch->pickup_branch_id],
                'destination branch' => [trim((string) $shipment->next_destination), trim((string) optional($destinationBranch)->name)],
                'origin country' => [(int) $shipment->from_country_id, (int) $batch->from_country_id],
                'origin province/state' => [(int) $shipment->from_state_id, (int) $batch->from_state_id],
                'destination country' => [(int) $shipment->to_country_id, (int) $batch->to_country_id],
                'destination province/state' => [(int) $shipment->to_state_id, (int) $batch->to_state_id],
            ];
        }
        $package = $shipment->packageShipments()->first();
        $checks += [
            'goods description' => [trim((string) optional($package)->description), trim((string) ($data['description'] ?? ''))],
            'package weight' => [(float) (optional($package)->weight ?? 0), (float) ($this->number($data['weight'] ?? 0) ?? 0)],
            'pieces' => [(float) (optional($package)->qty ?? 0), (float) ($data['pieces'] ?? 1)],
        ];
        return array_keys(array_filter($checks, fn ($values) => $values[0] !== $values[1]));
    }
    private function phone(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\+?\d+\.0+$/', $value)) $value = preg_replace('/\.0+$/', '', $value);
        $phone = preg_replace('/\D+/', '', $value);
        if (preg_match('/^(260|263)0(\d{9})$/', $phone, $parts)) $phone = $parts[1].$parts[2];
        return $phone;
    }
    private function phoneCandidates(string $value): array
    {
        $value = trim($value);
        if ($value === '') return [];
        if (preg_match('/^\+?\d+\.0+$/', $value)) $value = preg_replace('/\.0+$/', '', $value);

        $matches = [];
        foreach ($this->phonePatterns() as $pattern) {
            preg_match_all($pattern, $value, $found);
            $matches = array_merge($matches, $found[0] ?? []);
        }

        $candidates = [];
        foreach ($matches as $match) {
            $phone = $this->phone($match);
            if (preg_match('/^\d{7,15}$/', $phone)) {
                $identity = ConsignmentCustomerMatcher::phone($phone) ?? $phone;
                $candidates[$identity] ??= $phone;
            }
        }

        if (!$candidates) {
            $fallback = $this->phone($value);
            if (preg_match('/^\d{7,15}$/', $fallback)) $candidates[$fallback] = $fallback;
        }

        return array_values($candidates);
    }
    private function phonePatterns(): array
    {
        return [
            '/\+\s*\d(?:[\s().-]*\d){6,14}/u',
            '/(?<!\d)(?:260|263|86)(?:[\s().-]*\d){6,12}(?!\d)/u',
            '/(?<!\d)0(?:[\s().-]*\d){7,13}(?!\d)/u',
        ];
    }
    private function consigneeName(string $value): string
    {
        foreach ($this->phonePatterns() as $pattern) $value = preg_replace($pattern, ' ', $value);
        $value = preg_replace('/[\s\x{00A0}\/|,;]+/u', ' ', $value);
        return preg_replace('/\A[\s\x00,;\/|–—-]+|[\s\x00,;\/|–—-]+\z/u', '', $value);
    }
    private function savePhoneOverrides(ConsignmentImportBatch $batch, array $overrides, array $secondaryOverrides = []): void
    {
        if (!$overrides && !$secondaryOverrides) return;

        $rowIds = array_values(array_unique(array_filter(array_map(
            'intval',
            array_merge(array_keys($overrides), array_keys($secondaryOverrides))
        ))));
        $rows = $batch->rows()
            ->where('sheet_name', $batch->selected_sheet)
            ->whereIn('id', $rowIds)
            ->get()
            ->keyBy('id');
        foreach ($overrides as $rowId => $value) {
            $row = $rows->get((int) $rowId);
            if (!$row) continue;
            $cleaned = trim((string) $value);
            $row->update(['phone_override' => $cleaned === '' ? null : $this->phone($cleaned)]);
        }
        foreach ($secondaryOverrides as $rowId => $value) {
            $row = $rows->get((int) $rowId);
            if (!$row) continue;
            $cleaned = trim((string) $value);
            $row->update(['phone_override_2' => $cleaned === '' ? null : $this->phone($cleaned)]);
        }
    }
    private function number($value): ?float { $clean = preg_replace('/[^0-9.\-]/', '', (string) $value); return $clean !== '' && is_numeric($clean) ? (float) $clean : null; }
    private function findClientForImport(string $phone, string $name, ?string $phone2 = null): ?Client
    {
        $this->customerMatcher ??= new ConsignmentCustomerMatcher();
        return $this->customerMatcher->find($phone, $name, $phone2);
    }
    private function phonesMatch($left, $right): bool
    {
        $left=ConsignmentCustomerMatcher::phone($left); $right=ConsignmentCustomerMatcher::phone($right);
        return $left !== null && $left === $right;
    }
    private function resolveClient(array $data, ConsignmentImportBatch $batch): Client
    {
        if (!empty($data['_selected_customer_id'])) {
            $client = app(ImportCustomerSelection::class)->customer((int) $data['_selected_customer_id']);
            app(ImportCustomerSelection::class)->contacts($client);
            return $client;
        }
        $phone=ConsignmentCustomerMatcher::phone($data['phone']) ?? $data['phone'];
        $phone2=ConsignmentCustomerMatcher::phone($data['phone_2'] ?? null);
        $name=trim($data['consignee_name']);
        $this->customerMatcher ??= new ConsignmentCustomerMatcher();
        $client=$this->customerMatcher->find($phone, $name, $phone2, true, $batch->pickup_branch_id);
        if ($client) return $client;
        $email='imported+'.$phone.'.'.substr(sha1($this->normalise($name)),0,10).'@newworldcargo.invalid';
        $user=User::firstOrCreate(['email'=>$email], ['name'=>$name,'password'=>bcrypt(Str::random(40)),'responsible_mobile'=>$phone,'secondary_mobile'=>$phone2 ?: null,'role'=>4,'verified'=>0]);
        $client=Client::firstOrCreate(['user_id'=>$user->id], ['code'=>0,'name'=>$name,'email'=>$email,'responsible_name'=>$name,'responsible_mobile'=>$phone,'secondary_mobile'=>$phone2 ?: null,'branch_id'=>$batch->pickup_branch_id,'is_archived'=>0,'created_by'=>auth()->id()]);
        if (!$client->code) $client->update(['code'=>$client->id]);
        $this->customerMatcher->remember($client);
        return $client;
    }
    private function guessPhoneColumn(ConsignmentImportBatch $batch, array $usedColumns): ?string
    {
        $rows=$batch->rows()->where('sheet_name',$batch->selected_sheet)->where('spreadsheet_row','>',$batch->header_row)->orderBy('spreadsheet_row')->limit(30)->get();
        $columns=array_keys(optional($batch->rows()->where('sheet_name',$batch->selected_sheet)->where('spreadsheet_row',$batch->header_row)->first())->raw_values ?? []);
        $best=null; $bestScore=0;
        foreach ($columns as $column) {
            if (in_array($column,$usedColumns,true)) continue;
            $values=$rows->pluck('raw_values')->map(fn($values)=>trim((string)($values[$column] ?? '')))->filter(fn($value)=>$value !== '');
            if ($values->count() < 2) continue;
            $valid=$values->filter(fn($value)=>count($this->phoneCandidates($value)) > 0)->count();
            $score=$valid/$values->count();
            if ($valid >= 2 && $score > $bestScore) { $best=$column; $bestScore=$score; }
        }
        return $bestScore >= .7 ? $best : null;
    }
    private function normalise($value): string { return strtolower(trim(preg_replace('/[^a-z0-9]+/i',' ',(string)$value))); }
    private function normaliseAll(array $values): array { return array_map(fn($v)=>$this->normalise($v),$values); }
    private function aliases(): array { return array_merge(...array_values(array_map(fn($v)=>$v['aliases'], self::FIELDS))); }
    private function syncTargetConsignment(ConsignmentImportBatch $batch): void
    {
        $target = $batch->consignment_code ? Consignment::where('consignment_code', trim($batch->consignment_code))->first() : null;
        $data = ['mode' => $target ? 'update' : 'create', 'target_consignment_id' => optional($target)->id];
        if ($target) {
            $pickupBranch = $batch->pickup_branch_id
                ? Branch::find($batch->pickup_branch_id)
                : Branch::find($target->shipments()->whereNotNull('branch_id')->value('branch_id'));
            $destinationBranch = $batch->destination_branch_id
                ? Branch::find($batch->destination_branch_id)
                : Branch::whereRaw('LOWER(TRIM(name)) = ?', [strtolower(trim((string) $target->destination))])->first();

            if ($pickupBranch && $destinationBranch) {
                $data += [
                    'pickup_branch_id' => $pickupBranch->id,
                    'destination_branch_id' => $destinationBranch->id,
                ] + $this->branchLocationData($pickupBranch, $destinationBranch);
            }
            if (!$batch->consignment_status) {
                $data['consignment_status'] = $target->status;
            }
        }
        $batch->update($data);
    }

    private function branchLocationData(Branch $pickupBranch, Branch $destinationBranch): array
    {
        if (!$pickupBranch->country_id || !$pickupBranch->state_id || !$destinationBranch->country_id || !$destinationBranch->state_id) {
            throw ValidationException::withMessages(['pickup_branch_id' => 'The selected branches need a country and province/state configured in Branches before they can be used.']);
        }

        return [
            'branch_id' => $pickupBranch->id,
            'from_country_id' => $pickupBranch->country_id,
            'from_state_id' => $pickupBranch->state_id,
            'to_country_id' => $destinationBranch->country_id,
            'to_state_id' => $destinationBranch->state_id,
            'default_destination' => $destinationBranch->address ?: $destinationBranch->name,
        ];
    }
    private function guessConsignmentCode(ConsignmentImportBatch $batch, string $sheet): ?string
    {
        $rows = $batch->rows()->where('sheet_name', $sheet)->orderBy('spreadsheet_row')->limit(30)->get();
        foreach ($rows as $row) {
            $values = $row->raw_values; $columns = array_keys($values);
            foreach ($columns as $index => $column) {
                if (!in_array($this->normalise($values[$column]), ['job no','job number','consignment code','container','container no','container number'], true)) continue;
                for ($next = $index + 1; $next < count($columns); $next++) if (trim((string) $values[$columns[$next]]) !== '') return trim((string) $values[$columns[$next]]);
            }
        }
        foreach ($rows->where('spreadsheet_row', '<', $batch->header_row ?: 31) as $row) {
            foreach ($row->raw_values as $value) {
                $candidate = strtoupper(trim((string) $value));
                if (preg_match('/^[A-Z]{2,}[0-9]+[A-Z]*$/', $candidate)) return $candidate;
            }
        }
        return null;
    }
}
