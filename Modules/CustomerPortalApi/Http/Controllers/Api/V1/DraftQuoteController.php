<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\CustomerPortalApi\Http\Resources\PortalQuoteResource;
use Modules\CustomerPortalApi\Http\Resources\ShipmentDraftResource;
use Modules\CustomerPortalApi\Http\Resources\OnlineBookingResource;
use Modules\CustomerPortalApi\Models\PortalFile;
use Modules\CustomerPortalApi\Models\PortalQuote;
use Modules\CustomerPortalApi\Models\PortalShipmentDraft;
use Modules\CustomerPortalApi\Services\Pricing\MobileBookingQuoteSigner;
use Modules\CustomerPortalApi\Services\PortalBookingInput;
use Modules\CustomerPortalApi\Http\Resources\ShipmentResource;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\OnlineBookingRequest;
use Modules\Cargo\Entities\Country;
use Modules\Cargo\Entities\Package;
use Modules\Cargo\Entities\PackageShipment;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Entities\ShipmentSetting;
use Modules\Cargo\Entities\State;
use Modules\Cargo\Services\OnlineBookingService;

class DraftQuoteController extends PortalController
{
    public function drafts(Request $request)
    {
        $drafts = PortalShipmentDraft::where('client_id', $this->customerContext->requireClient()->id)
            ->whereIn('status', ['draft', 'quoted'])
            ->orderByDesc('updated_at')->limit(100)->get();
        return $this->success($request, $drafts->map(function ($draft) use ($request) {
            return (new ShipmentDraftResource($draft))->resolve($request);
        })->values()->all());
    }

    public function createDraft(Request $request)
    {
        if ($this->accountMismatch($request)) return $this->accountConflict($request);
        $key = $request->header('Idempotency-Key');
        if ($key !== null && !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/Di', $key)) {
            return $this->problem($request,'VALIDATION_FAILED','Invalid booking request identifier.',422);
        }
        $key = $key === null ? null : strtolower($key);
        $validator = Validator::make($request->all(), [
            'payload' => ['required', 'array'],
            'expiresAt' => ['sometimes', 'nullable', 'date'],
        ]);
        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'A valid draft payload is required.', 422, $validator->errors()->toArray());
        }

        $client = $this->customerContext->requireClient();
        return DB::transaction(function () use ($request,$client,$key) {
            if ($key !== null) {
                // Serialize keyed creation even if both requests initially see no draft.
                // The existing unique (client_id,idempotency_key) index is the final guard.
                Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
                $existing = PortalShipmentDraft::where('client_id',$client->id)
                    ->where('idempotency_key',$key)->first();
                if ($existing) {
                    if ($existing->status === 'deleted' || !self::samePayload($existing->payload,$request->input('payload'))) {
                        return $this->problem($request,'IDEMPOTENCY_KEY_REUSED','Check the original booking request before retrying.',409);
                    }
                    return $this->success($request,$this->submissionState($existing,$request));
                }
            }
            $draft = PortalShipmentDraft::create([
                'client_id' => $client->id,
                'status' => 'draft',
                'payload' => $request->input('payload'),
                'expires_at' => $request->input('expiresAt'),
                'idempotency_key' => $key,
                'revision' => 1,
            ]);
            return $this->success($request, $key === null
                ? (new ShipmentDraftResource($draft))->resolve($request)
                : $this->submissionState($draft,$request), 201);
        },3);
    }

    public function showDraft(Request $request, $draft)
    {
        if ($this->accountMismatch($request)) return $this->accountConflict($request);
        $model = $this->ownedDraft($draft);
        if (!$model) return $this->problem($request, 'NOT_FOUND', 'Draft not found.', 404);
        return $this->success($request, (new ShipmentDraftResource($model))->resolve($request));
    }

    /** Read-only exact recovery, including a deleted tombstone or the linked booking.
     * An absent key is NOT proof that an in-flight create cannot still commit. */
    public function submissionByKey(Request $request, $key)
    {
        if ($this->accountMismatch($request)) return $this->accountConflict($request);
        $model = PortalShipmentDraft::where('client_id',$this->customerContext->requireClient()->id)
            ->where('idempotency_key',strtolower($key))->first();
        if (!$model) return $this->success($request,null);
        return $this->success($request,$this->submissionState($model,$request));
    }

    public function submissionByDraft(Request $request, $draft)
    {
        if ($this->accountMismatch($request)) return $this->accountConflict($request);
        $model = PortalShipmentDraft::where('client_id',$this->customerContext->requireClient()->id)->whereKey($draft)->first();
        if (!$model) return $this->problem($request,'NOT_FOUND','Booking request not found.',404);
        return $this->success($request,$this->submissionState($model,$request));
    }

    public function updateDraft(Request $request, $draft)
    {
        if ($this->accountMismatch($request)) return $this->accountConflict($request);
        $validator = Validator::make($request->all(), [
            'payload' => ['sometimes', 'array'],
            'expiresAt' => ['sometimes', 'nullable', 'date'],
        ]);
        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the draft fields.', 422, $validator->errors()->toArray());
        }
        return DB::transaction(function () use ($request,$draft) {
            $model = $this->ownedDraft($draft,true);
            if (!$model) return $this->problem($request, 'NOT_FOUND', 'Draft not found.', 404);
            if (!in_array($model->status,['draft','quoted'],true) || $this->revisionConflict($request, $model)) {
                return $this->problem($request, 'REVISION_CONFLICT', 'The draft has changed since it was loaded.', 409);
            }
            if ($request->has('payload')) $model->payload = $request->input('payload');
            if ($request->has('expiresAt')) $model->expires_at = $request->input('expiresAt');
            $model->revision = ((int) ($model->revision ?: 1)) + 1;
            $model->save();
            return $this->success($request, (new ShipmentDraftResource($model))->resolve($request));
        },3);
    }

    public function deleteDraft(Request $request, $draft)
    {
        if ($this->accountMismatch($request)) return $this->accountConflict($request);
        return DB::transaction(function () use ($request,$draft) {
            $model = $this->ownedDraft($draft,true);
            if (!$model) return $this->problem($request, 'NOT_FOUND', 'Draft not found.', 404);
            if (!in_array($model->status,['draft','quoted'],true) || $this->revisionConflict($request, $model)) {
                return $this->problem($request, 'REVISION_CONFLICT', 'The draft has changed since it was loaded.', 409);
            }
            $model->status = 'deleted';
            $model->revision = ((int) ($model->revision ?: 1)) + 1;
            $model->save();
            return response()->noContent(204)->withHeaders(['X-Request-ID' => (string) $request->attributes->get('portal_request_id')]);
        },3);
    }

    public function submitDraft(Request $request, $draft)
    {
        if ($this->accountMismatch($request)) return $this->accountConflict($request);
        $model = $this->ownedDraft($draft);
        if (!$model) return $this->problem($request, 'NOT_FOUND', 'Draft not found.', 404);
        // Replay the authoritative receipt even if the reviewed quote has since expired.
        if ($model->status === 'submitted') {
            $booking = $this->linkedBooking($model);
            return $booking ? $this->success($request,$this->bookingReceipt($model,$booking,$request))
                : $this->problem($request,'REVISION_CONFLICT','Booking receipt requires review.',409);
        }
        if (!in_array($model->status, ['draft', 'quoted'], true)) return $this->problem($request, 'NOT_FOUND', 'Draft not found.', 404);
        if ($this->revisionConflict($request, $model)) return $this->problem($request, 'REVISION_CONFLICT', 'This request has changed. Refresh it and try again.', 409);

        $payload = (array) $model->payload;
        $validated = PortalBookingInput::validate($payload);
        if ($validated['errors']) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Complete the shipment request before submitting it.', 422, $validated['errors']);
        }
        $form = $validated['form'];
        $payload['form'] = $form;
        $cargoRows = $validated['rows'];
        $service = $payload['service'];
        try {
            app(\Modules\CustomerPortalApi\Services\BookingServiceArea::class)->validate($service,
                ['latitude' => $form['pickupLatitude'] ?? null, 'longitude' => $form['pickupLongitude'] ?? null],
                ['latitude' => $form['destinationLatitude'] ?? null, 'longitude' => $form['destinationLongitude'] ?? null]);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return $this->problem($request, 'OUTSIDE_SERVICE_AREA', collect($exception->errors())->flatten()->first(), 422, $exception->errors());
        }

        // Validate explicitly selected branches before price checks or booking creation.
        // Legacy requests without an explicit branch retain their existing fallback.
        $strict = ($payload['version'] ?? null) === 1;
        $branch = null;
        foreach (['pickup','destination'] as $point) {
            $field = $point.'BranchId';
            if (!isset($form[$field])) continue;
            $selected = Branch::where('is_archived', 0)->whereKey($form[$field])->first();
            if (!$selected) return $this->problem($request,'VALIDATION_FAILED','Select an available branch.',422, ['form.'.$field=>['This branch is unavailable.']]);
            if ($strict && in_array($service,['local','intercity','import'],true)) {
                $country = Country::whereKey($selected->country_id)->first();
                $zambia = $country && strtoupper((string)$country->iso2) === 'ZM';
                if ($service === 'import' && $point === 'pickup') {
                    if (!$country || $zambia || strcasecmp(trim((string)$country->name),trim($form['originCountry'])) !== 0) {
                        return $this->problem($request,'VALIDATION_FAILED','Select an international origin office in the stated country.',422,['form.'.$field=>['The origin country does not match the office.']]);
                    }
                } elseif (!$zambia) {
                    return $this->problem($request,'VALIDATION_FAILED','Select a branch in Zambia.',422,['form.'.$field=>['The branch is outside Zambia.']]);
                }
            }
            if ($point === 'pickup') $branch = $selected;
        }
        if ($strict && $service === 'import' && (!isset($form['destinationBranchId']) || isset($form['destinationLatitude'])) &&
            !app(\Modules\CustomerPortalApi\Services\BookingServiceArea::class)->contains('intercity',$form['destinationLatitude'] ?? null,$form['destinationLongitude'] ?? null)) {
            return $this->problem($request,'OUTSIDE_SERVICE_AREA','Select a destination in Zambia.',422,['form.destination'=>['Select a destination in Zambia.']]);
        }
        if (!$branch) {
            $branch = Branch::where('is_archived',0)->whereIn('country_id',Country::where('iso2','ZM')->pluck('id'))->orderBy('id')->first();
            if (!$branch && !$strict) $branch = Branch::where('is_archived',0)->orderBy('id')->first();
        }
        if (!$branch) return $this->problem($request, 'DEPENDENCY_UNAVAILABLE', 'No collection branch is available right now.', 503);

        $client = $this->customerContext->requireClient();
        $quote = null;
        $requiresSignedQuote = app(\Modules\Cargo\Services\MobilePricingSettings::class)->advancePricingEnabled($service);
        if ($requiresSignedQuote) {
            try {
                $quote = app(MobileBookingQuoteSigner::class)->requireValidQuote(
                    (array) ($payload['pricing'] ?? []),
                    (int) $client->id,
                    $service
                );
                if ($service === 'local') {
                    app(MobileBookingQuoteSigner::class)->validateLocalDraft($quote, $payload, $cargoRows);
                }
                if ($service === 'intercity' && (!$strict || (int) $quote->amount_minor <= 0)) {
                    throw new \InvalidArgumentException('Refresh your City-to-City price.');
                }
                if ($strict) {
                    app(MobileBookingQuoteSigner::class)->validateVersionedDraft($quote, $payload, $cargoRows);
                }
                if (($quote->assumptions['pricingStatus'] ?? '') !== 'priced') {
                    // Only accept a server-issued review request after all signature,
                    // ownership, expiry, service, route and cargo checks above.
                    if (!$strict || $service !== 'import' ||
                        ($quote->assumptions['reviewOnly'] ?? false) !== true ||
                        ($quote->assumptions['pricingStatus'] ?? '') !== 'pending_operations_pricing' ||
                        (int) $quote->amount_minor !== 0) {
                        throw new \InvalidArgumentException('A priced quote is required.');
                    }
                }
            } catch (\InvalidArgumentException $exception) {
                return $this->problem($request, 'QUOTE_REQUIRED', 'Refresh your price before submitting this booking.', 422, [], true);
            }
        }

        try {
            $booking = app(OnlineBookingService::class)->createFromPortalDraft(
                $model, $client, $branch, $payload, $cargoRows, $quote, (int) ($model->revision ?: 1)
            );
        } catch (\DomainException $exception) {
            return $this->problem($request, 'REVISION_CONFLICT', $exception->getMessage(), 409);
        } catch (\Throwable $exception) {
            report($exception);
            return $this->problem($request, 'ORDER_SUBMISSION_FAILED', 'We could not create your booking request. Your draft is still safe.', 500);
        }

        return $this->success($request, $this->bookingReceipt($model,$booking,$request), $booking->wasRecentlyCreated ? 201 : 200);
    }

    private function locationProfile(string $text): array
    {
        $value = strtolower($text);
        $countryName = str_contains($value, 'china') ? 'China' : (str_contains($value, 'zimbabwe') ? 'Zimbabwe' : 'Zambia');
        $country = Country::where('covered', 1)->where('name', $countryName)->firstOrFail();
        $preferredState = $countryName === 'China' ? 'Guangdong' : ($countryName === 'Zambia' && str_contains($value, 'kitwe') ? 'Copperbelt' : ($countryName === 'Zambia' ? 'Lusaka' : null));
        $stateQuery = State::where('covered', 1)->where('country_id', $country->id);
        $state = $preferredState ? (clone $stateQuery)->where('name', 'like', '%' . $preferredState . '%')->first() : null;
        return ['country' => $country, 'state' => $state ?: $stateQuery->orderBy('id')->firstOrFail()];
    }

    private function cargoTotals(array $rows): array
    {
        $weight = collect($rows)->sum(fn ($row) => (float) ($row['weight'] ?? 0));
        $amount = collect($rows)->sum(fn ($row) => (float) ($row['amount'] ?? 0));

        return [
            'weight' => $weight > 0 ? $weight : max(1, count($rows)),
            'amount' => max(0, $amount),
        ];
    }

    private function createShipmentPackageRows(Shipment $shipment, array $rows): void
    {
        $packageId = Package::orderBy('id')->value('id');
        if (!$packageId) return;

        foreach ($rows as $row) {
            PackageShipment::create([
                'package_id' => $packageId,
                'shipment_id' => $shipment->id,
                'description' => $row['name'],
                'weight' => $row['weight'] ?: null,
                'length' => 1,
                'width' => 1,
                'height' => 1,
                'qty' => $row['quantity'],
            ]);
        }
    }

    private function shipmentEvidenceFromPayload(array $payload, int $clientId): array
    {
        $draft = (array) ($payload['draft'] ?? []);
        $attachments = array_merge((array) ($draft['cargoPhotos'] ?? []), array_filter([$draft['supportingDocument'] ?? null]));
        $fileIds = collect($attachments)
            ->map(fn ($attachment) => is_array($attachment) ? ($attachment['fileId'] ?? null) : null)
            ->filter()
            ->unique()
            ->values();
        if ($fileIds->isEmpty()) return [];

        return PortalFile::where('client_id', $clientId)
            ->whereIn('file_id', $fileIds->all())
            ->where('status', 'scan_pending')
            ->get()
            ->map(fn (PortalFile $file) => [
                'file_id' => (string) $file->file_id,
                'name' => (string) $file->original_name,
                'content_type' => (string) $file->content_type,
                'size_bytes' => (int) $file->size_bytes,
                'purpose' => (string) $file->purpose,
            ])
            ->values()
            ->all();
    }

    public function createQuote(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'transportMode' => ['required', 'in:air,sea'],
            'deliveryOption' => ['required', 'string', 'max:50'],
            'snapshot' => ['required', 'array'],
        ]);
        if ($validator->fails()) return $this->problem($request, 'VALIDATION_FAILED', 'A valid quote request is required.', 422, $validator->errors()->toArray());

        $client = $this->customerContext->requireClient();
        $quote = PortalQuote::create([
            'client_id' => $client->id,
            'draft_id' => $request->input('draftId'),
            'transport_mode' => $request->input('transportMode'),
            'delivery_option' => $request->input('deliveryOption'),
            'snapshot' => $request->input('snapshot'),
            'currency' => 'USD',
            'amount_minor' => 0,
            'assumptions' => ['pricingStatus' => 'pending_operations_pricing'],
            'status' => 'active',
            'expires_at' => now()->addHours(24),
            'revision' => 1,
        ]);
        return $this->success($request, (new PortalQuoteResource($quote))->resolve($request), 201);
    }

    public function showQuote(Request $request, $quote)
    {
        $model = PortalQuote::where('client_id', $this->customerContext->requireClient()->id)->whereKey($quote)->first();
        if (!$model) return $this->problem($request, 'NOT_FOUND', 'Quote not found.', 404);
        return $this->success($request, (new PortalQuoteResource($model))->resolve($request));
    }

    private function ownedDraft($id, bool $lock = false)
    {
        $query = PortalShipmentDraft::where('client_id', $this->customerContext->requireClient()->id)->whereKey($id)->where('status', '!=', 'deleted');
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function linkedBooking(PortalShipmentDraft $draft)
    {
        return $draft->online_booking_id ? OnlineBookingRequest::where('client_id',$draft->client_id)
            ->whereKey($draft->online_booking_id)->first() : null;
    }

    private function submissionState(PortalShipmentDraft $draft, Request $request): array
    {
        $state = (new ShipmentDraftResource($draft))->resolve($request);
        if ($draft->status === 'deleted') $state['payload'] = null;
        $state['submissionKey'] = $draft->idempotency_key;
        $state['service'] = $draft->payload['service'] ?? null;
        $booking = $draft->status === 'submitted' ? $this->linkedBooking($draft) : null;
        $state['booking'] = $booking ? $this->bookingReceipt($draft,$booking,$request) : null;
        return $state;
    }

    private function bookingReceipt(PortalShipmentDraft $draft, OnlineBookingRequest $booking, Request $request): array
    {
        return ['draftId'=>(string)$draft->id] + (new OnlineBookingResource($booking))->resolve($request);
    }

    private function accountMismatch(Request $request): bool
    {
        $expected = $request->header('X-NWC-Booking-Account');
        return $expected !== null && (string) $this->customerContext->user()?->id !== $expected;
    }

    private function accountConflict(Request $request)
    {
        return $this->problem($request,'FORBIDDEN','The booking account has changed. Sign in again.',403);
    }

    private static function samePayload($left,$right): bool
    {
        // JSON object key order is irrelevant; array order is significant.
        $canonical = function ($value) use (&$canonical) {
            if (!is_array($value)) return $value;
            if (!array_is_list($value)) ksort($value);
            foreach ($value as $key=>$child) $value[$key]=$canonical($child);
            return $value;
        };
        return json_encode($canonical($left)) === json_encode($canonical($right));
    }

    private function revisionConflict(Request $request, $model)
    {
        $expected = $request->header('If-Match');
        if ($expected === null || $expected === '') return false;
        return !preg_match('/^[1-9][0-9]*$/D',trim($expected, '"')) ||
            (string) ($model->revision ?: 1) !== trim($expected, '"');
    }
}
