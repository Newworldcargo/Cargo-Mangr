<?php

namespace Modules\Cargo\Services\Mobile;

use InvalidArgumentException;
use RuntimeException;

/** Trusted backend inputs. These jobs are never also written as Laravel mobile offers. */
trait TruckDispatch
{
    private function scenarioAccess(string $principal): void
    {
        if ($this->credentials['tenant'] !== 'nwc_rehearsal'
            || !preg_match('/^[0-9a-f]{64}$/D', $this->credentials[$principal] ?? '')) {
            throw new RuntimeException('SCENARIO_WRITES_DISABLED');
        }
    }

    private static function engineId(string $id): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $id)) throw new InvalidArgumentException('INVALID_ENGINE_ID');
    }

    private static function pin(array $p): array
    {
        self::fields($p, ['lat','lon']);
        foreach (['lat'=>90,'lon'=>180] as $axis=>$limit) {
            if (!is_numeric($p[$axis] ?? null) || !is_finite((float)$p[$axis]) || abs($p[$axis]) > $limit) {
                throw new InvalidArgumentException('INVALID_PIN');
            }
        }
        return ['lat'=>(float)$p['lat'], 'lon'=>(float)$p['lon']];
    }

    /** The caller supplies one verified origin and destination per role, never an address string. */
    private function itinerary(array $input): array
    {
        self::fields($input, ['reference','scenario','mass_g','pickup','destination','warehouse','agent','branch']);
        $legs = match ($input['scenario'] ?? '') {
            'customer_customer' => [['pickup','destination']],
            'customer_warehouse' => [['pickup','warehouse']],
            'warehouse_customer' => [['warehouse','destination']],
            'agent_customer' => [['agent','destination']],
            'customer_agent_warehouse' => [['pickup','agent'],['agent','warehouse']],
            default => throw new InvalidArgumentException('UNSUPPORTED_ITINERARY'),
        };
        $points = array_unique(array_merge(...$legs));
        if (array_diff(array_keys($input), ['reference','scenario','mass_g','branch'], $points)
            || !preg_match(self::ID, $input['reference'] ?? '') || !is_int($input['mass_g'] ?? null)
            || $input['mass_g'] < 1 || !is_int($input['branch'] ?? null) || $input['branch'] < 1) {
            throw new InvalidArgumentException('INVALID_ITINERARY');
        }
        foreach ($points as $name) $pins[$name] = self::pin($input[$name] ?? []);
        $requests = [];
        // Collections use a shared truck pool. Branch previews only query their dedicated fleet.
        $truck = $this->credentials['tenant'] === 'nwc_rehearsal' ? 'nwc_truck' : 'truck_'.$input['branch'];
        $reference = $input['reference'];
        if (count($legs) === 2) {
            // Bind the onward warehouse as well as the first drop to this chain.
            $reference .= '/'.json_encode($pins, JSON_THROW_ON_ERROR);
        }
        foreach ($legs as $i=>[$start,$end]) {
            $requests[] = ['profile'=>'dispatch.delivery','external_ref'=>hash('sha256',$reference.'/'.$i),
                'capability'=>$end === 'agent' ? 'agent_'.$input['branch'] : $truck,
                'pickup'=>$pins[$start], 'destination'=>$pins[$end], 'mass_g'=>$input['mass_g'],
                'radius_m'=>config('nwc_matching.radius_m'), 'assignment_mode'=>$end === 'agent' ? 'offer' : 'employee_auto'] + self::demandOptions();
        }
        return $requests;
    }

    public function truckPreview(array $input): array
    {
        $summary = [];
        foreach ($this->itinerary($input) as $request) {
            $plan = $this->request('planner','/v1/plans',$request,$request['external_ref']);
            $ids = self::ranking($plan);
            $summary[] = ['resource'=>str_starts_with($request['capability'],'agent_') ? 'agent' : 'truck',
                'state'=>$plan['state'],'shortlist_count'=>count($ids),'recommended'=>$ids[0] ?? null];
        }
        return $summary;
    }

    public function beginLeg(array $input, string $key, ?string $previous = null): array
    {
        $this->scenarioAccess('delivery');
        $legs = $this->itinerary($input);
        if ($previous !== null) {
            self::engineId($previous);
            if (count($legs) !== 2) throw new InvalidArgumentException('UNEXPECTED_PREDECESSOR');
            $old = $this->request('delivery','/v1/demands/'.$previous);
            self::verifyLeg($old,$legs[0]);
            if (($old['id'] ?? '') !== $previous || ($old['state'] ?? '') !== 'completed' || ($old['custody'] ?? '') !== 'recipient') {
                throw new RuntimeException('HANDOFF_REQUIRED');
            }
        }
        $leg = $legs[$previous === null ? 0 : 1];
        $job = $this->request('delivery','/v1/demands',$leg,$key);
        self::verifyLeg($job,$leg);
        return self::jobSummary($job);
    }

    private static function verifyLeg(array $job, array $leg): void
    {
        foreach ($leg as $field=>$value) {
            $actual = $job[$field] ?? null;
            if (is_array($value)) $actual = self::pin($actual ?? []);
            if ($actual !== $value) throw new RuntimeException('LEG_MISMATCH');
        }
    }

    public function leg(string $id): array
    {
        $this->scenarioAccess('delivery');
        self::engineId($id);
        return self::jobSummary($this->request('delivery','/v1/demands/'.$id),$id);
    }

    private static function jobSummary(array $job, ?string $id = null): array
    {
        self::engineId($job['id'] ?? '');
        if (($id !== null && $id !== $job['id']) || ($job['profile'] ?? '') !== 'dispatch.delivery'
            || !is_int($job['version'] ?? null) || $job['version'] < 1 || empty($job['state']) || empty($job['custody'])
            || (in_array($job['state'],['assigned','offered','in_transit'],true) && (empty($job['rider']) || empty($job['vehicle'])))) {
            throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        }
        return array_intersect_key($job,array_flip(['id','version','state','custody','rider','vehicle','offer_id','expires_at']));
    }

    public function legAction(string $id, string $action, array $body, string $key): array
    {
        $this->scenarioAccess('delivery');
        self::engineId($id);
        if (!in_array($action,['accept','decline','pickup','deliver','cancel','return'],true)) {
            throw new InvalidArgumentException('INVALID_LEG_ACTION');
        }
        self::fields($body,['version','rider','offer_id','evidence_ref']);
        self::proof($body,'rider');
        $job = self::jobSummary($this->request('delivery',"/v1/demands/$id/$action",$body,$key),$id);
        if ($job['version'] <= $body['version']) throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        return $job;
    }

    private static function proof(array $body, string $person): void
    {
        if (!is_int($body['version'] ?? null) || $body['version'] < 1
            || !preg_match(self::ID,$body[$person] ?? '') || !preg_match(self::ID,$body['evidence_ref'] ?? '')) {
            throw new InvalidArgumentException('INVALID_EVIDENCE');
        }
    }

    /** One open-ended truck run. Only the isolated rehearsal may claim inventory. */
    public function multiStop(array $input, string $key, bool $publish = false): array
    {
        if ($publish) $this->scenarioAccess('control');
        self::fields($input,['depot','radius_m','start_at','finish_by','stops','parcels','travel_s','capability','evidence_ref']);
        if (!preg_match('/^(nwc_truck|truck_[1-9][0-9]*)$/D',$input['capability'] ?? '')
            || !is_array($input['stops'] ?? null) || !array_is_list($input['stops']) || count($input['stops']) < 2
            || empty($input['parcels']) || !array_is_list($input['parcels'])
            || ($publish && !preg_match(self::ID,$input['evidence_ref'] ?? ''))) {
            throw new InvalidArgumentException('INVALID_MANIFEST');
        }
        if (count($input['stops']) > 12 || count($input['parcels']) > 100) {
            throw new InvalidArgumentException('SPLIT_REQUIRED');
        }
        $input['depot'] = self::pin($input['depot'] ?? []);
        $parties = $parcels = [];
        foreach ($input['stops'] as $i=>$stop) {
            self::fields($stop,['id','party','position','ready_at','finish_by','service_s','authority_ref']);
            foreach (['id','party','authority_ref'] as $field) {
                if (!preg_match(self::ID,$stop[$field] ?? '')) throw new InvalidArgumentException('INVALID_STOP');
            }
            if (isset($parties[$stop['id']])) throw new InvalidArgumentException('DUPLICATE_STOP');
            $parties[$stop['id']] = $stop['party'];
            $input['stops'][$i]['position'] = self::pin($stop['position'] ?? []);
        }
        foreach ($input['parcels'] as $parcel) {
            self::fields($parcel,['ref','pickup','delivery','mass_g','volume_l','clearance_mm','helpers']);
            if (!preg_match(self::ID,$parcel['ref'] ?? '') || isset($parcels[$parcel['ref']])
                || !isset($parties[$parcel['pickup'] ?? ''],$parties[$parcel['delivery'] ?? ''])
                || $parcel['pickup'] === $parcel['delivery']) throw new InvalidArgumentException('INVALID_PARCEL');
            $parcels[$parcel['ref']] = $parcel;
        }
        $result = $publish ? $this->request('control','/v1/dispatch/routes/multi',$input,$key)
            : $this->request('planner','/v1/routes/multi',$input,$key);
        if (($result['state'] ?? '') !== ($publish ? 'published' : 'draft')
            || ($result['multi']['capability'] ?? null) !== $input['capability']) {
            throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        }
        if (!empty($result['reason']) && !$publish) return $this->summary($result);
        // Verify the response is a complete permutation with each unload after its pickup.
        $aboard = [];
        $grams = $litres = 0;
        foreach ($result['itinerary'] ?? [] as $i=>$step) {
            $stop = $step['stop_id'] ?? '';
            if (!isset($parties[$stop]) || $parties[$stop] !== ($step['party'] ?? null)
                || ($result['sequence'][$i]['agent'] ?? null) !== $stop) throw new RuntimeException('INVALID_STOP_ORDER');
            unset($parties[$stop]);
            foreach ($step['unload'] as $ref) {
                if (($aboard[$ref]['delivery'] ?? null) !== $stop) throw new RuntimeException('INVALID_UNLOAD');
                $grams -= $aboard[$ref]['mass_g'];
                $litres -= $aboard[$ref]['volume_l'];
                unset($aboard[$ref]);
            }
            foreach ($step['load'] as $ref) {
                if (($parcels[$ref]['pickup'] ?? null) !== $stop) throw new RuntimeException('INVALID_PICKUP');
                $aboard[$ref] = $parcels[$ref];
                $grams += $parcels[$ref]['mass_g'];
                $litres += $parcels[$ref]['volume_l'];
                unset($parcels[$ref]);
            }
            if ($grams !== $step['after_g'] || $litres !== $step['after_l']) throw new RuntimeException('INVALID_LOAD');
        }
        if ($parties || $parcels || $aboard) throw new RuntimeException('INCOMPLETE_SEQUENCE');
        return $this->summary($result);
    }

    public function roundAction(string $id, string $action, array $body, string $key): array
    {
        self::engineId($id);
        $extra = match ($action) {
            'publish','ack','breakdown','resume','cancel','discard' => [],
            'stop' => ['party','stop_id','position','condition','delivered','picked_up'],
            'handover' => ['from','to','received','position','condition'],
            'reroute' => ['position','travel_s'],
            'transfer' => ['to','vehicle','position','received','condition','next_leg_s','release_ref','acceptance_ref'],
            default => throw new InvalidArgumentException('INVALID_ROUND_ACTION'),
        };
        $principal = in_array($action,['ack','handover','stop'],true) ? 'receipts' : 'control';
        $this->scenarioAccess($principal);
        self::proof($body,'driver');
        self::fields($body,array_merge(['driver','version','evidence_ref'],$extra));
        if (array_diff($extra,array_keys($body))) throw new InvalidArgumentException('INCOMPLETE_COMMAND');
        if (isset($body['position'])) $body['position'] = self::pin($body['position']);
        if ($action === 'transfer' && (!preg_match(self::ID,$body['release_ref'])
            || !preg_match(self::ID,$body['acceptance_ref']) || $body['release_ref'] === $body['acceptance_ref']
            || $body['to'] === $body['driver'] || $body['condition'] !== 'good' || empty($body['received']))) {
            throw new InvalidArgumentException('INVALID_TRANSFER');
        }
        $path = match ($action) {
            'stop' => '/v1/handovers/stop',
            'handover' => '/v1/handovers',
            'ack' => "/v1/routes/$id/ack",
            default => "/v1/dispatch/routes/$id/$action",
        };
        if (in_array($action,['handover','stop'],true)) $body['route_id'] = $id;
        $result = $this->request($principal,$path,$body,$key);
        if (($result['id'] ?? null) !== $id || ($result['version'] ?? null) !== $body['version']+1
            || ($action === 'transfer' && (($result['driver'] ?? null) !== $body['to'] || ($result['vehicle'] ?? null) !== $body['vehicle']))) {
            throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        }
        return $this->summary($result);
    }
}
