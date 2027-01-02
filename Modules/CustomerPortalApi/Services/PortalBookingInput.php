<?php

namespace Modules\CustomerPortalApi\Services;

/**
 * Submission-only validation. Draft creation/editing deliberately accepts partial
 * records. Version 1 is the mobile form contract; unversioned portal clients
 * retain optional legacy fields and numeric/currency-string compatibility.
 */
final class PortalBookingInput
{
    private const SERVICES = ['local', 'intercity', 'import', 'custom'];
    private const MAX_ROWS = 100;
    private const MAX_QUANTITY = 100000;
    private const MAX_WEIGHT = 100000;
    private const MAX_VALUE = 999999999999;

    public static function validate(array $payload, ?int $now = null): array
    {
        $errors = [];
        $error = function (string $key, string $message) use (&$errors) {
            $errors[$key][] = $message;
        };
        $strict = array_key_exists('version', $payload);
        if ($strict && $payload['version'] !== 1) $error('version', 'This booking form version is not supported.');
        $service = $payload['service'] ?? null;
        if (!in_array($service, self::SERVICES, true)) {
            $error('service', 'Select a supported booking service.');
            $service = '';
        }

        $form = $payload['form'] ?? null;
        if (!is_array($form)) {
            $error('form', 'Complete the booking details.');
            $form = [];
        }
        $draft = $payload['draft'] ?? null;
        if ($strict && (!is_array($draft) || ($draft['service'] ?? null) !== $service || ($form['service'] ?? null) !== $service)) {
            $error('service', 'The booking details do not match the selected service.');
        }
        foreach (['pickup'=>1000,'destination'=>1000,'recipient'=>255] as $field=>$max) {
            $value = self::text($form[$field] ?? null, $max);
            if ($value === null || $value === '') $error('form.'.$field, 'Enter the '.$field.' details.');
            else $form[$field] = $value;
        }
        $phone = self::phone($form['phone'] ?? null, $strict, $service !== 'local');
        if (!$phone || ($strict && $service === 'local' && !str_starts_with($phone,'+260'))) {
            $error('form.phone', 'Enter a valid receiver phone number.');
        } else $form['phone'] = $phone;
        $requiresSender = $strict && in_array($service,['local','intercity','custom'],true);
        if ($requiresSender || (isset($form['sender']) && $form['sender'] !== '')) {
            $sender = self::text($form['sender'] ?? null,255);
            if ($sender === null || $sender === '') $error('form.sender','Enter the sender name.');
            else $form['sender'] = $sender;
        }
        if ($requiresSender || (isset($form['senderPhone']) && $form['senderPhone'] !== '')) {
            $senderPhone = self::phone($form['senderPhone'] ?? null, $strict, $service !== 'local');
            if (!$senderPhone || ($strict && $service === 'local' && !str_starts_with($senderPhone,'+260'))) {
                $error('form.senderPhone','Enter a valid sender phone number.');
            } else $form['senderPhone'] = $senderPhone;
        }
        foreach (['supplierCompany'=>255,'supplierNotes'=>4000,'instructions'=>4000] as $field=>$max) {
            if (isset($form[$field])) {
                $value = self::text($form[$field],$max);
                if ($value === null) $error('form.'.$field,'Check the length of these details.');
                else $form[$field] = $value;
            }
        }
        if (isset($form['supplierEmail'])) {
            $email = self::text($form['supplierEmail'],254);
            if ($email === null || ($email !== '' && !filter_var($email,FILTER_VALIDATE_EMAIL))) {
                $error('form.supplierEmail','Enter a valid supplier email address.');
            } else $form['supplierEmail'] = $email;
        }

        foreach (['pickup','destination'] as $point) {
            $lat = $form[$point.'Latitude'] ?? null;
            $lng = $form[$point.'Longitude'] ?? null;
            if (in_array($service,['local','intercity'],true) || $lat !== null || $lng !== null) {
                if (!self::coordinate($lat,90) || !self::coordinate($lng,180)) {
                    $error('form.'.$point,'Select a complete, valid location.');
                } else {
                    $form[$point.'Latitude'] = (float)$lat;
                    $form[$point.'Longitude'] = (float)$lng;
                }
            }
            $branch = $form[$point.'BranchId'] ?? null;
            if ($branch !== null && (!is_string($branch) && !is_int($branch) || !preg_match('/^[1-9][0-9]{0,19}$/D',(string)$branch))) {
                $error('form.'.$point.'BranchId','Select a valid branch.');
            } elseif ($branch !== null) $form[$point.'BranchId'] = (string)$branch;
        }
        if ($strict && in_array($service,['local','intercity'],true) &&
            self::coordinate($form['pickupLatitude'] ?? null,90) && self::coordinate($form['pickupLongitude'] ?? null,180) &&
            self::coordinate($form['destinationLatitude'] ?? null,90) && self::coordinate($form['destinationLongitude'] ?? null,180) &&
            (float)$form['pickupLatitude'] === (float)$form['destinationLatitude'] &&
            (float)$form['pickupLongitude'] === (float)$form['destinationLongitude']) {
            $error('form.destination','Choose a different destination location.');
        }
        if ($service === 'import') {
            if ($strict && (self::text($form['originCountry'] ?? null,120) ?: '') === '') $error('form.originCountry','Select the origin country.');
            if ($strict && !isset($form['pickupBranchId'])) $error('form.pickupBranchId','Select an origin office.');
            if ($strict || isset($form['transportMode'])) {
                if (!in_array($form['transportMode'] ?? null,['air','sea'],true)) $error('form.transportMode','Select air or sea freight.');
            }
            if ($strict && !isset($form['destinationBranchId']) &&
                (!self::coordinate($form['destinationLatitude'] ?? null,90) || !self::coordinate($form['destinationLongitude'] ?? null,180))) {
                $error('form.destination','Choose a receiving branch or a complete destination pin.');
            }
        }
        if ($service === 'intercity' && ($strict || isset($form['fulfilment'])) &&
            !in_array($form['fulfilment'] ?? null,['collection','door_delivery'],true)) {
            $error('form.fulfilment','Select a collection option.');
        }
        if ($service === 'intercity' && $strict && isset($form['schedule']) && $form['schedule'] !== 'next_available') {
            $error('form.schedule','Select the available collection option.');
        }
        if ($service === 'local') {
            if ($strict && !in_array($form['vehicleType'] ?? null,['scooter','small_van','cargo_van'],true)) $error('form.vehicleType','Select a delivery vehicle.');
            if (isset($form['handling']) && !in_array($form['handling'],['standard','fragile'],true)) $error('form.handling','Select a valid handling option.');
            if ($strict || isset($form['schedule'])) {
                if (!in_array($form['schedule'] ?? null,['as_soon_as_possible','later_today','scheduled'],true)) $error('form.schedule','Select a pickup option.');
                elseif ($form['schedule'] === 'scheduled' && !self::futurePickup($form['scheduledAt'] ?? null, $now ?? time())) {
                    $error('form.scheduledAt','Choose a current or future pickup time.');
                }
            }
        }
        if ($service === 'custom' && $strict && !in_array($form['requestType'] ?? null,['cargo','business','other'],true)) {
            $error('form.requestType','Select a custom request type.');
        }

        $rows = self::rows($payload['cargoRows'] ?? null,$strict,$error,'cargoRows');
        if ($strict && is_array($draft)) {
            $draftRows = self::rows($draft['cargoItems'] ?? null,true,$error,'draft.cargoItems');
            $ids = [];
            foreach (is_array($draft['cargoItems'] ?? null) ? $draft['cargoItems'] : [] as $i=>$row) {
                $id = is_array($row) ? self::text($row['id'] ?? null,255) : null;
                if ($id === null || $id === '' || isset($ids[$id])) $error('draft.cargoItems.'.$i.'.id','Re-add this cargo item.');
                else $ids[$id] = true;
            }
            if ($draftRows !== $rows) $error('cargoRows','Cargo details changed. Review the cargo again.');
            foreach (['local'=>['vehicle'=>'vehicleType','handling'=>'handling','schedule'=>'schedule'],
                'import'=>['method'=>'transportMode','originCountry'=>'originCountry'],
                'intercity'=>['fulfilment'=>'fulfilment','schedule'=>'schedule'],
                'custom'=>['requestType'=>'requestType']][$service] ?? [] as $raw=>$projected) {
                if (($draft[$raw] ?? null) !== ($form[$projected] ?? null)) $error('form.'.$projected,'Booking details changed. Review the request again.');
            }
        }
        return ['form'=>$form,'rows'=>$rows,'errors'=>$errors];
    }

    private static function text($value, int $max): ?string
    {
        if (!is_string($value)) return null;
        $value = trim($value);
        return mb_strlen($value) <= $max ? $value : null;
    }

    private static function phone($value, bool $strict, bool $allowNational): ?string
    {
        if (!is_string($value)) return null;
        $value = trim($value);
        if (!preg_match('/^(?:\+|00)?[0-9().\s-]+$/D',$value)) return null;
        $digits = preg_replace('/\D/','',$value);
        if (str_starts_with($value,'+')) $number = $digits;
        elseif (str_starts_with($value,'00')) $number = substr($digits,2);
        elseif (preg_match('/^0[679][0-9]{8}$/D',$digits)) $number = '260'.substr($digits,1);
        elseif (preg_match('/^260[679][0-9]{8}$/D',$digits)) $number = $digits;
        // Keep a national contact as entered when its country is unknown.
        elseif ($allowNational && preg_match('/^(?!00)[0-9]{10}$/D', $digits)) return $digits;
        elseif (!$strict && preg_match('/^[679][0-9]{8}$/D',$digits)) $number = '260'.$digits;
        elseif (!$strict) $number = $digits;
        else return null;
        if (!preg_match('/^[1-9][0-9]{7,14}$/D',$number) ||
            (str_starts_with($number,'260') && !preg_match('/^260[679][0-9]{8}$/D',$number))) return null;
        return '+'.$number;
    }

    private static function coordinate($value, int $max): bool
    {
        return is_numeric($value) && is_finite((float)$value) && abs((float)$value) <= $max;
    }

    private static function futurePickup($value, int $now): bool
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,3})?(?:Z|[+-]\d{2}:\d{2})$/D',$value,$m)) return false;
        if ((int)$m[1] < 1000 || !checkdate((int)$m[2],(int)$m[3],(int)$m[1]) || (int)$m[4]>23 || (int)$m[5]>59 || (int)$m[6]>59) return false;
        if (preg_match('/[+-](\d{2}):(\d{2})$/D',$value,$offset) && ((int)$offset[1]>23 || (int)$offset[2]>59)) return false;
        $timestamp = strtotime($value);
        return $timestamp !== false && intdiv($timestamp,60) >= intdiv($now,60);
    }

    private static function decimal($value, float $max, bool $strict, bool $currency = false): ?float
    {
        if ($value === null || (!$strict && $value === '')) return 0.0;
        if (!$strict && is_string($value)) {
            $value = trim($value);
            if ($currency && str_starts_with($value,'$')) $value = substr($value,1);
            if (!preg_match('/^\d+(?:\.\d+)?$/D',$value)) return null;
        }
        if (($strict && !is_int($value) && !is_float($value)) || !is_numeric($value)) return null;
        $number = (float)$value;
        return is_finite($number) && $number >= 0 && $number <= $max ? $number : null;
    }

    private static function rows($input, bool $strict, callable $error, string $prefix): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input)<1 || count($input)>self::MAX_ROWS) {
            $error($prefix,'Add between 1 and 100 cargo items.');
            return [];
        }
        $rows = [];
        $weightTotal = 0.0; $valueTotal = 0.0;
        foreach ($input as $i=>$row) {
            $field = $prefix.'.'.$i;
            if (!is_array($row)) { $error($field,'Enter a valid cargo item.'); continue; }
            $name = self::text($row['name'] ?? (!$strict ? ($row['description'] ?? null) : null),255);
            $quantity = $row['quantity'] ?? (!$strict ? ($row['qty'] ?? null) : null);
            if (!$strict && is_string($quantity) && preg_match('/^\d+$/D',$quantity)) $quantity = (float)$quantity;
            $quantityOk = (is_int($quantity) || is_float($quantity)) && is_finite((float)$quantity) &&
                floor((float)$quantity) === (float)$quantity && $quantity >= 1 && $quantity <= self::MAX_QUANTITY;
            $weight = $strict && array_key_exists('weight',$row) && $row['weight'] === null ? null : self::decimal($row['weight'] ?? (!$strict ? ($row['totalWeight'] ?? null) : null),self::MAX_WEIGHT,$strict);
            $amount = $strict && array_key_exists('amount',$row) && $row['amount'] === null ? null : self::decimal($row['amount'] ?? (!$strict ? ($row['price'] ?? $row['bill'] ?? null) : null),self::MAX_VALUE,$strict,true);
            if ($name === null || $name === '') $error($field.'.name','Enter a cargo description.');
            if (!$quantityOk) $error($field.'.quantity','Enter a whole quantity from 1 to 100,000.');
            if ($weight === null) $error($field.'.weight','Enter a valid non-negative weight.');
            if ($amount === null) $error($field.'.amount','Enter a valid non-negative declared value.');
            if ($name === null || $name === '' || !$quantityOk || $weight === null || $amount === null) continue;
            $rows[] = ['name'=>$name,'quantity'=>(int)$quantity,'weight'=>$weight,'amount'=>$amount];
            $weightTotal += $weight * $quantity;
            $valueTotal += $amount * $quantity;
        }
        if ($weightTotal>self::MAX_WEIGHT || $valueTotal>self::MAX_VALUE) $error($prefix,'Cargo totals exceed supported limits.');
        return $rows;
    }
}
