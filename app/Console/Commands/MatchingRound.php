<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Cargo\Services\Mobile\CollectionPlanner;

final class MatchingRound extends Command
{
    protected $signature = 'nwc:matching {action : ready, courier, observe, shift, roster, plan or route}
        {--key= : Stable command ID for a write} {--id= : Opaque driver or route ID for a read}
        {--rehearsal : Use the isolated verification tenant}';
    protected $description = 'Run private NWC collection planning. Writes take one approved JSON document on stdin.';

    public function handle(): int
    {
        try {
            $engine = new CollectionPlanner($this->option('rehearsal'));
            $action = $this->argument('action');
            if (in_array($action, ['observe','shift','plan','courier'], true)) {
                if (stream_isatty(STDIN)) throw new \InvalidArgumentException('JSON_STDIN_REQUIRED');
                $body = stream_get_contents(STDIN, 16385);
                if (strlen($body) > 16384) throw new \InvalidArgumentException('BODY_LIMIT');
                $input = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($input)) throw new \InvalidArgumentException('INVALID_INPUT');
            }
            $result = match ($action) {
                'courier' => $this->option('rehearsal') ? throw new \InvalidArgumentException('INVALID_TENANT')
                    : app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class)->observe($input),
                'ready' => $engine->ready(),
                'route' => $engine->route((string) $this->option('id')),
                'roster' => $engine->roster((string) $this->option('id')),
                'observe','shift','plan' => $engine->$action($input, (string) $this->option('key')),
                default => throw new \InvalidArgumentException('INVALID_ACTION'),
            };
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            return empty($result['reason']) ? 0 : 2;
        } catch (\Throwable $e) {
            $this->error(preg_match('/^[A-Z_]{2,64}$/D', $e->getMessage()) ? $e->getMessage() : 'MATCHING_FAILED');
            return 1;
        }
    }
}
