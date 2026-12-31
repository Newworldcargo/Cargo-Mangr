<?php

namespace App\Services;

use App\Models\Consignment;
use App\Models\ConsignmentImportBatch;
use App\Models\ConsignmentImportRow;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Package;
use Modules\Cargo\Entities\PackageShipment;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Services\BranchAccessService;

class PendingParcelContact
{
    public static function isMissingPhone(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['', '-', '–', '—', 'n/a', 'na', 'none', 'no phone', 'no number', 'no contact'], true);
    }

    public function accessibleBranches(User $user, Consignment $consignment): Collection
    {
        if (! $user->can('import-consignments')) {
            return new Collection();
        }

        $branches = DB::table('consignment_pending_parcel_access')
            ->where('user_id', $user->id)
            ->where('consignment_id', $consignment->id)
            ->pluck('branch_id');

        if ($branches->isEmpty()) {
            $branches = app(BranchAccessService::class)->branchIdsFor($user);
        }

        return Branch::whereIn('id', $branches)->where('is_archived', 0)->orderBy('name')->get(['id', 'name']);
    }

    public function viewablePendingParcels(User $user, Consignment $consignment, Collection $branches)
    {
        return $consignment->shipments()->where('contact_pending', true)
            ->where(function ($query) use ($user, $branches) {
                $query->whereIn('branch_id', $branches->modelKeys());
                if ($user->can('import-consignments')) {
                    $query->orWhereExists(fn ($import) => $import->selectRaw('1')->from('consignment_import_rows as source_row')
                        ->join('consignment_import_batches as batch', 'batch.id', '=', 'source_row.batch_id')
                        ->whereColumn('source_row.shipment_id', 'shipments.id')
                        ->where('source_row.status', 'imported')->where('source_row.import_action', 'created')
                        ->where('batch.created_by', $user->id));
                }
            });
    }

    public function workbookEligible(ConsignmentImportBatch $batch, ConsignmentImportRow $row): bool
    {
        $phoneColumn = $batch->mappings['phone'] ?? $batch->mappings['consignee_name'] ?? null;
        $errors = array_keys($row->validation_errors ?? []);
        $rawPhone = (string) ($row->raw_values[$phoneColumn] ?? '');
        $phoneMissing = self::isMissingPhone($rawPhone)
            || ($phoneColumn === ($batch->mappings['consignee_name'] ?? null) && !preg_match('/\d/', $rawPhone));
        $onlyMissingName = $errors === ['consignee_name'];

        return $row->sheet_name === $batch->selected_sheet
            && $row->spreadsheet_row >= $batch->data_start_row
            && $row->status === 'invalid' && ! $row->shipment_id && ! $row->selected_customer_id
            && ($onlyMissingName || ($phoneMissing && ! $row->phone_override && ! $row->phone_override_2
                && in_array('phone', $errors, true)
                && ! array_diff($errors, ['consignee_name', 'phone'])))
            && preg_match('/^[A-Za-z0-9]+(?:[-\/]?[A-Za-z0-9]+)*$/D', $row->mapped_values['hawb_number'] ?? '');
    }

    public function eligibleWorkbookRows(ConsignmentImportBatch $batch, Collection $rows): Collection
    {
        $counts = $rows->countBy(fn ($row) => strtoupper($row->mapped_values['hawb_number'] ?? ''));

        return $rows->filter(fn ($row) => $this->workbookEligible($batch, $row)
            && $counts->get(strtoupper($row->mapped_values['hawb_number'])) === 1);
    }

    public function register(Consignment $consignment, array $data, ?ConsignmentImportRow $source = null): Shipment
    {
        $lock = Cache::lock('consignment-import-confirm', 300);
        abort_unless($lock->get(), 409, 'Another consignment import is in progress. Try again shortly.');

        try {
            return DB::transaction(function () use ($consignment, $data, $source) {
                $consignment = Consignment::whereKey($consignment->id)->lockForUpdate()->firstOrFail();
                if ($source) {
                    $source = ConsignmentImportRow::whereKey($source->id)->lockForUpdate()->firstOrFail();
                    if ($source->shipment_id) {
                        $existing = Shipment::where('consignment_id', $consignment->id)->find($source->shipment_id);
                        abort_unless($existing, 409, 'This workbook row has already been processed.');
                        return $existing;
                    }
                    abort_unless($this->workbookEligible($source->batch, $source), 422, 'This workbook row needs other corrections.');
                }

                $code = strtoupper(trim($data['code'] ?? ''));
                if ($code !== '' && ($existing = Shipment::where('code', $code)->lockForUpdate()->first())) {
                    if (! $source && $existing->contact_pending && (int) $existing->consignment_id === (int) $consignment->id
                        && (int) $existing->branch_id === (int) $data['branch_id']) {
                        return $existing;
                    }
                    throw ValidationException::withMessages(['code' => 'This tracking code already belongs to a shipment.']);
                }
                if ($code === '') {
                    do {
                        $code = 'PEND-' . Str::upper(Str::random(16));
                    } while (Shipment::where('code', $code)->exists());
                }

                $package = Package::query()->orderBy('id')->firstOrFail();
                $weight = $data['weight'] ?? 0;
                $amount = $data['amount'] ?? 0;
                $shipment = Shipment::create([
                    'consignment_id' => $consignment->id, 'code' => $code, 'client_id' => null,
                    'contact_pending' => true, 'warehouse_mark' => $data['mark'] ?? null,
                    'branch_id' => $data['branch_id'], 'next_destination' => $data['next_destination'] ?? $consignment->destination,
                    'reciver_name' => $data['name'] ?? null, 'reciver_address' => $data['address'] ?? null,
                    'from_country_id' => $data['from_country_id'] ?? null, 'from_state_id' => $data['from_state_id'] ?? null,
                    'to_country_id' => $data['to_country_id'] ?? null, 'to_state_id' => $data['to_state_id'] ?? null,
                    'type' => Shipment::PICKUP, 'status_id' => Shipment::PENDING_STATUS, 'client_status' => Shipment::CLIENT_STATUS_CREATED,
                    'payment_type' => Shipment::POSTPAID, 'shipping_cost' => $amount, 'amount_to_be_collected' => $amount,
                    'shipping_date' => $data['shipping_date'], 'total_weight' => $weight,
                ]);
                PackageShipment::create([
                    'package_id' => $package->id, 'shipment_id' => $shipment->id, 'description' => $data['description'] ?? null,
                    'weight' => $weight, 'qty' => $data['pieces'],
                ]);
                if ($source) {
                    $source->update(['status' => 'imported', 'shipment_id' => $shipment->id, 'import_action' => 'created', 'included' => false, 'validation_errors' => []]);
                    app(ShipmentImportHistory::class)->record($shipment, $source, null);
                }
                app(AuditLogService::class)->createLog('shipment_contact_pending', $shipment, null, [],
                    ['tracking' => $code, 'source_row_id' => $source?->id], 'Parcel registered with contact pending.');
                $consignment->touch();

                return $shipment;
            }, 3);
        } finally {
            $lock->release();
        }
    }

    public function attach(Shipment $shipment, array $data, User $actor): void
    {
        DB::transaction(function () use ($shipment, $data, $actor) {
            $consignment = Consignment::whereKey($shipment->consignment_id)->lockForUpdate()->firstOrFail();
            $shipment = Shipment::where('consignment_id', $consignment->id)
                ->where('branch_id', $shipment->branch_id)->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            abort_unless($shipment->contact_pending && ! $shipment->client_id, 409, 'This parcel already has an assigned contact.');
            $phone = ConsignmentCustomerMatcher::phone($data['phone']);
            if (! $phone) {
                throw ValidationException::withMessages(['phone' => 'Enter a valid phone number with its country code.']);
            }

            $selection = app(ImportCustomerSelection::class);
            $match = app(ConsignmentCustomerMatcher::class)->find($phone, $data['name']);
            if ($match) {
                $normalize = fn ($name) => preg_replace('/[^\pL\pN]/u', '', mb_strtolower($name));
                if ($normalize($match->name) !== $normalize($data['name'])) {
                    throw ValidationException::withMessages(['phone' => 'This number belongs to a customer with a different name. Verify the consignee details.']);
                }
                $client = $selection->customer($match->id);
                $selection->contacts($client);
            } else {
                abort_unless($actor->can('create-customers'), 403, 'An authorized operator must create this customer account first.');
                $parts = preg_split('/\s+/', trim($data['name']), 2);
                $client = $selection->createStaffCustomer([
                    'first_name' => $parts[0], 'last_name' => $parts[1] ?? '', 'contact_name' => $data['name'],
                    'phone' => $phone, 'email' => $data['email'] ?? '',
                ], (int) $shipment->branch_id, $actor, 'pending_parcel_customer_created', 'Customer created for a contact-pending parcel.');
            }

            $shipment->update([
                'client_id' => $client->id, 'contact_pending' => false, 'client_phone' => $phone,
                'reciver_name' => $client->name, 'reciver_phone' => $phone,
            ]);
            app(AuditLogService::class)->createLog('shipment_contact_linked', $shipment, null,
                ['contact_pending' => true], ['contact_pending' => false, 'client_id' => $client->id], 'Contact linked to existing tracking code.');
            $consignment->touch();
        }, 3);
    }
}
