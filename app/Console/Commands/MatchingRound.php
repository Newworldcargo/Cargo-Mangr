<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Cargo\Services\Mobile\CollectionPlanner;

final class MatchingRound extends Command
{
    protected $signature = 'nwc:matching {action : ready, courier, observe, shift, roster, matrix, fleet-plan, plan, route, multi, multi-publish, preview, begin, leg, leg-action or round-action}
        {--operation= : Approved action for the supplied route or leg ID}
        {--key= : Stable command ID for a write} {--id= : Opaque driver or route ID for a read}
        {--rehearsal : Use the isolated verification tenant}';
    protected $description = 'Run private NWC collection planning. Writes take one approved JSON document on stdin.';

    public function handle(): int
    {
        try {
            $engine = new CollectionPlanner($this->option('rehearsal'));
            $action = $this->argument('action');
            if (in_array($action, ['fleet-plan','observe','shift','plan','courier','matrix','multi','multi-publish','preview','begin','leg-action','round-action'], true)) {
                if (stream_isatty(STDIN)) throw new \InvalidArgumentException('JSON_STDIN_REQUIRED');
                $limit = $action === 'fleet-plan' ? CollectionPlanner::FLEET_LIMIT : 16384;
                $body = stream_get_contents(STDIN, $limit + 1);
                if (strlen($body) > $limit) throw new \InvalidArgumentException('BODY_LIMIT');
                $input = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($input)) throw new \InvalidArgumentException('INVALID_INPUT');
            }
            $result = match ($action) {
                'courier' => $this->option('rehearsal') ? throw new \InvalidArgumentException('INVALID_TENANT')
                    : app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class)->observe($input),
                'multi','multi-publish' => $engine->multiStop($input,(string)$this->option('key'),$action==='multi-publish'),
                'fleet-plan' => $engine->fleetPreview($input, (string) $this->option('key')),
                'matrix' => $engine->travelTimes($input),
                'preview' => $engine->truckPreview($input),
                'begin' => $engine->beginLeg($input,(string)$this->option('key'),$this->option('id')),
                'leg' => $engine->leg((string)$this->option('id')),
                'leg-action' => $engine->legAction((string)$this->option('id'),(string)$this->option('operation'),
                    $input,(string)$this->option('key')),
                'round-action' => $engine->roundAction((string)$this->option('id'),(string)$this->option('operation'),
                    $input,(string)$this->option('key')),
                'ready' => $engine->ready(),
                'route' => $engine->route((string) $this->option('id')),
                'roster' => $engine->roster((string) $this->option('id')),
                'observe','shift','plan' => $engine->$action($input, (string) $this->option('key')),
                default => throw new \InvalidArgumentException('INVALID_ACTION'),
            };
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            if ($action === 'fleet-plan') return empty($result['unassigned']) ? 0 : 2;
            if ($action === 'preview') return in_array(0,array_column($result,'shortlist_count'),true) ? 2 : 0;
            return !empty($result['reason']) || in_array($result['state'] ?? '', [
                'NO_FEASIBLE_MATCH','SEARCH_LIMIT_REACHED','exhausted','discrepancy'
            ],true) ? 2 : 0;
        } catch (\Throwable $e) {
            $this->error(preg_match('/^[A-Z_]{2,64}$/D', $e->getMessage()) ? $e->getMessage() : 'MATCHING_FAILED');
            return 1;
        }
    }
}
