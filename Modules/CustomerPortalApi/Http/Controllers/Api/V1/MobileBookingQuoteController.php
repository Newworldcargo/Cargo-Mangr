<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Modules\CustomerPortalApi\Services\Pricing\{RoadRouting, RoadRoutingUnavailable};
use Modules\Cargo\Entities\ShipmentSetting;
use Modules\Cargo\Services\MobilePricingSettings;
use Modules\Cargo\Services\UnsupportedMobilePricingRoute;
use Modules\CustomerPortalApi\Models\PortalQuote;
use Modules\CustomerPortalApi\Services\Pricing\MobileBookingQuoteCalculator;
use Modules\CustomerPortalApi\Services\Pricing\ImportQuoteCurrency;
use Modules\Billing\Services\ShippingTariff;
use Modules\CustomerPortalApi\Services\Pricing\MobileBookingQuoteSigner;

class MobileBookingQuoteController extends PortalController
{
    public function store(Request $request, MobileBookingQuoteCalculator $calculator, MobileBookingQuoteSigner $signer, MobilePricingSettings $pricingSettings)
    {
        $validator = Validator::make($request->all(), [
            'service' => ['required', 'in:local,intercity,import,custom'],
            'bookingType' => ['required', 'in:local_delivery,city_to_city,international_import,custom_request'],
            'pickup' => ['required', 'array'],
            'pickup.city' => ['nullable', 'string', 'max:120'],
            'pickup.area' => ['nullable', 'string', 'max:255'],
            'pickup.branchId' => ['nullable', 'string', 'max:60'],
            'pickup.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'pickup.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'destination' => ['required', 'array'],
            'destination.city' => ['nullable', 'string', 'max:120'],
            'destination.area' => ['nullable', 'string', 'max:255'],
            'destination.branchId' => ['nullable', 'string', 'max:60'],
            'destination.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'destination.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'receivingHub' => ['nullable', 'array'],
            'receivingHub.city' => ['nullable', 'string', 'max:120'],
            'receivingHub.area' => ['nullable', 'string', 'max:255'],
            'receivingHub.branchId' => ['nullable', 'string', 'max:60'],
            'receivingHub.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'receivingHub.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'distanceKm' => ['nullable', 'numeric', 'min:0', 'max:25000'],
            'vehicleType' => ['nullable', 'in:scooter,small_van,cargo_van'],
            'transportMode' => ['nullable', 'in:air,sea'],
            'onwardDelivery' => ['nullable', 'in:collection,local,intercity'],
            'onwardVehicleType' => ['nullable', 'in:scooter,small_van,cargo_van'],
            'fulfilment' => ['nullable', 'string', 'max:60'],
            'scheduledAt' => ['nullable','string','max:80'],
            'schedule' => ['nullable', 'string', 'max:60'],
            'cargo' => ['required', 'array'],
            'cargo.items' => ['sometimes', 'array', 'max:100'],
            'cargo.items.*' => ['array'],
            'cargo.items.*.name' => ['required','string','max:255'],
            'cargo.items.*.quantity' => ['required','integer','between:1,100000'],
            'cargo.items.*.weight' => ['nullable','numeric','between:0,100000'],
            'cargo.items.*.amount' => ['nullable','numeric','between:0,999999999999'],
            'cargo.totalWeight' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'cargo.totalVolume' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'cargo.category' => ['nullable', 'in:general,small_parcels,special,motorbike,heavy'],
            'cargo.declaredValue' => ['nullable', 'numeric', 'between:0,999999999999'],
            'cargo.fragile' => ['required', 'boolean'],
            'cargo.packageType' => ['nullable', 'in:standard,container'],
        ]);

        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'A valid booking quote request is required.', 422, $validator->errors()->toArray());
        }

        $input = $validator->validated();
        // Route/vehicle previews may omit rows; populated rows must have honest totals.
        $items = $input['cargo']['items'] ?? [];
        if ($input['service'] === 'intercity' && (!$items || collect($items)->contains(
            fn ($row) => ($row['weight'] ?? 0) <= 0
        ))) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Choose a size or enter a weight for each parcel.', 422);
        }
        if ($items) {
            $kg = collect($items)->sum(fn ($row) => $row['quantity'] * ($row['weight'] ?? 0));
            $value = collect($items)->sum(fn ($row) => $row['quantity'] * ($row['amount'] ?? 0));
            if ($kg > 100000 || $value > 999999999999 ||
                abs($kg - ($input['cargo']['totalWeight'] ?? 0)) > 0.000001 ||
                abs($value - ($input['cargo']['declaredValue'] ?? 0)) > 0.000001) {
                return $this->problem($request,'VALIDATION_FAILED','Check the total cargo weight and declared value.',422);
            }
        }
        try {
            app(\Modules\CustomerPortalApi\Services\BookingServiceArea::class)->validate($input['service'], $input['pickup'], $input['destination']);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return $this->problem($request, 'OUTSIDE_SERVICE_AREA', collect($exception->errors())->flatten()->first(), 422, $exception->errors());
        }
        if (!$this->bookingTypeMatchesService($input['service'], $input['bookingType'])) {
            return $this->problem($request, 'VALIDATION_FAILED', 'The booking type does not match the selected service.', 422, [
                'bookingType' => ['Select the correct booking type for this service.'],
            ]);
        }

        $client = $this->customerContext->requireClient();
        $advance = $pricingSettings->advancePricingEnabled($input['service']);
        $defaultCurrency = strtoupper((string) (ShipmentSetting::getVal('mobile_pricing_currency') ?: config('customerportalapi.booking_pricing.currency', 'ZMW')));
        $currency = $input['service'] === 'import' ? 'USD' : $defaultCurrency;
        $preview = null;
        $calculation = ['total'=>0, 'distanceKm'=>$input['distanceKm'] ?? null,
                'estimatedDurationMinutes'=>null, 'pricingStatus'=>'pending_operations_pricing', 'breakdown'=>[]];
        $reviewOnly = false;
        try {
            if ($input['service'] === 'import' && ($input['onwardDelivery'] ?? 'collection') !== 'collection') {
                // Both tariff-backed and legacy routes need a verifiable domestic leg.
                app(\Modules\CustomerPortalApi\Services\BookingServiceArea::class)->validate(
                    $input['onwardDelivery'], $input['receivingHub'] ?? [], $input['destination']
                );
            }
            $road = null;
            if ($advance && $input['service'] === 'local') {
                $items = $input['cargo']['items'] ?? [];
                $weights = Validator::make(['items'=>$items], [
                    'items.*'=>'array','items.*.quantity'=>'sometimes|integer|between:1,100000',
                    'items.*.weight'=>'nullable|numeric|between:0,100000',
                ]);
                if ($weights->fails()) return $this->problem($request,'VALIDATION_FAILED','Check cargo weights and quantities.',422);
                $kg = collect($items)->sum(fn ($row) => ($row['quantity'] ?? 1)*($row['weight'] ?? 0));
                if ($kg > 0 && abs($kg-($input['cargo']['totalWeight'] ?? 0)) > 0.000001) {
                    return $this->problem($request,'VALIDATION_FAILED','Check the total cargo weight.',422);
                }
                $routing = app(RoadRouting::class);
                if ($routing->enabled()) {
                    if (RateLimiter::hit('road-quote:'.$client->id,60) > 10) {
                        return $this->problem($request,'TOO_MANY_QUOTES','Please wait a minute before requesting another route.',429,[],true);
                    }
                    $road = $routing->local($input['pickup'],$input['destination']);
                }
            }
            if ($advance || in_array($input['service'], ['import', 'intercity'], true)) {
                $estimate = app(\Modules\CustomerPortalApi\Services\Pricing\ImportTariffQuote::class)->calculate($input, $this->pricingRates(), previewOnly: !$advance)
                    ?? $calculator->calculate($input, $pricingSettings->ratesFor($input,$this->pricingRates()), $road);
                if ($input['service'] === 'import') {
                    $source = strtoupper($estimate['currency'] ?? $defaultCurrency);
                    $rate = app(ShippingTariff::class)->exchangeRate($source, 'USD');
                    $estimate = ImportQuoteCurrency::inUsd($estimate, $source, $rate);
                }
                if ($advance) {
                    $calculation = $estimate;
                } elseif (is_finite($estimate['total']) && $estimate['total'] > 0) {
                    $preview = $estimate['total'];
                }
            }
        } catch (RoadRoutingUnavailable $exception) {
            return $this->problem($request,'ROUTE_UNAVAILABLE','We could not verify the road distance. Please try again.',503,[],true);
        } catch (UnsupportedMobilePricingRoute $exception) {
            if ($advance) {
                return $this->problem($request, 'UNSUPPORTED_ROUTE', $exception->getMessage(), 422, [], false);
            }
            $reviewOnly = $advance;
        } catch (InvalidArgumentException | \DomainException | \Illuminate\Validation\ValidationException $exception) {
            if ($advance && $input['service'] === 'local') {
                return $this->problem($request, 'PRICING_NOT_CONFIGURED', 'Pricing is not available for this service in the current environment.', 503, [], true);
            }
            $reviewOnly = $advance;
        }
        if ($input['service'] === 'intercity' && ($reviewOnly || !is_finite($calculation['total']) ||
            $calculation['total'] <= 0 || $calculation['pricingStatus'] !== 'priced')) {
            return $this->problem($request, 'PRICING_NOT_CONFIGURED', 'A price is unavailable for this route. Please try again later.', 503, [], true);
        }
        // Display estimates never change the signed amount or invoice.
        if (!$advance && $input['service'] === 'local') {
            try {
                $rates = $pricingSettings->ratesFor($input, $this->pricingRates());
                if (($rates['local']['base_fee'] ?? 0) > 0) {
                    $routing = app(RoadRouting::class);
                    if ($routing->enabled()) {
                        if (RateLimiter::hit('road-quote:'.$client->id, 60) > 10) {
                            throw new RoadRoutingUnavailable();
                        }
                        $road = $routing->local($input['pickup'], $input['destination']);
                    }
                    $estimate = $calculator->calculate($input, $rates, $road);
                    if (is_finite($estimate['total']) && $estimate['total'] > 0) {
                        $preview = $estimate['total'];
                        foreach (['distanceKm', 'distanceSource', 'estimatedDurationMinutes'] as $field) {
                            $calculation[$field] = $estimate[$field];
                        }
                    }
                }
            } catch (InvalidArgumentException | RoadRoutingUnavailable $exception) {
                // Manual bookings still work when a rate or routing provider is unavailable.
            }
        }
        $expiresAt = now()->addMinutes(max(1, (int) config('customerportalapi.booking_pricing.quote_minutes', 15)));
        $quote = PortalQuote::create([
            'client_id' => $client->id,
            'transport_mode' => (string) ($input['transportMode'] ?? $input['service']),
            'delivery_option' => (string) ($input['fulfilment'] ?? $input['vehicleType'] ?? 'standard'),
            'snapshot' => ['request' => $input, 'calculation' => $calculation],
            'currency' => $currency,
            'amount_minor' => max(0, (int) round($calculation['total'] * 100)),
            'assumptions' => ['pricingStatus' => $calculation['pricingStatus'], 'reviewOnly' => $reviewOnly],
            'status' => 'active',
            'expires_at' => $expiresAt,
            'revision' => 1,
        ]);

        $unavailable = false;
        if ($input['service'] === 'local' && ($input['schedule'] ?? 'as_soon_as_possible') === 'as_soon_as_possible') {
            try {
                $unavailable = app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class)->unavailableNow(
                    max(1,(int) ceil(1000 * (float) ($input['cargo']['totalWeight'] ?? 0))),
                    $input['vehicleType'] ?? null, (int) ($input['pickup']['branchId'] ?? 0));
            } catch (\Throwable $error) {
                // A missing availability signal must not take down pricing.
                report($error);
            }
        }

        $quotePayload = [
            'quoteId' => (string) $quote->id,
            'customerId' => (string) $client->id,
            'service' => $input['service'],
            'bookingType' => $input['bookingType'],
            'currency' => $currency,
            'total' => (float) $calculation['total'],
            'distanceKm' => $calculation['distanceKm'],
            'expiresAt' => $expiresAt->toIso8601String(),
            'revision' => 1,
            'requestHash' => $signer->requestHash($input),
        ];

        return $this->success($request, [
            'source' => 'server',
            'quoteId' => (string) $quote->id,
            'currency' => $currency,
            'total' => (float) $calculation['total'],
            'formattedTotal' => $calculation['pricingStatus'] === 'pending_operations_pricing'
                ? 'Price to be confirmed by our team' : $this->formattedTotal((float) $calculation['total'], $currency),
            'distanceKm' => $calculation['distanceKm'],
            'distanceSource' => $calculation['distanceSource'] ?? null,
            'estimatedDurationMinutes' => $calculation['estimatedDurationMinutes'],
            'expiresAt' => $expiresAt->toIso8601String(),
            'quotePayload' => $quotePayload,
            'quoteSignature' => $signer->sign($quotePayload),
            'breakdown' => [
                'pricingStatus' => $calculation['pricingStatus'],
                'charges' => $calculation['breakdown'],
                ...($unavailable ? ['courierAvailability' => 'unavailable'] : []),
                ...($preview === null ? [] : ['estimatedTotal' => $preview]),
            ],
        ] + (($calculation['distanceSource'] ?? null) === 'osm_road' ? [
            'distanceAttribution'=>'Â© OpenStreetMap contributors https://www.openstreetmap.org/copyright',
        ] : []), 201);
    }

    private function pricingRates(): array
    {
        $rates = (array) config('customerportalapi.booking_pricing.services', []);
        $configuredBase = $rates['local']['base_fee'] ?? null;
        $configuredPerKm = $rates['local']['per_km'] ?? null;
        $rates['local']['base_fee'] = is_numeric($configuredBase) ? (float) $configuredBase : (float) ShipmentSetting::getCost('def_shipping_cost');
        $rates['local']['per_km'] = is_numeric($configuredPerKm) ? (float) $configuredPerKm : (float) ShipmentSetting::getCost('def_mile_cost');

        return $rates;
    }

    private function bookingTypeMatchesService(string $service, string $bookingType): bool
    {
        return [
            'local' => 'local_delivery',
            'intercity' => 'city_to_city',
            'import' => 'international_import',
            'custom' => 'custom_request',
        ][$service] === $bookingType;
    }

    private function formattedTotal(float $total, string $currency): string
    {
        return $currency === 'ZMW'
            ? 'K ' . number_format($total, 2)
            : $currency . ' ' . number_format($total, 2);
    }
}
