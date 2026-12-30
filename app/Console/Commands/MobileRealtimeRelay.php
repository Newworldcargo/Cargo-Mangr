<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Cargo\Services\Mobile\Realtime;

class MobileRealtimeRelay extends Command
{
    protected $signature = 'mobile:relay {--once}';
    protected $description = 'Relay committed staging app changes to the local WebSocket gateway';

    public function handle(Realtime $realtime): int
    {
        if (!$realtime->enabled()) return 1;
        $retry = 1;
        do {
            try {
                $count = $realtime->relay();
                if ($retry > 1) $this->info('Relay restored');
                $retry = 1;
                if (!$this->option('once') && $count < 100) sleep(1);
            } catch (\Throwable $e) {
                $this->error('Publication deferred. '.get_class($e));
                if ($this->option('once')) return 1;
                sleep($retry);
                $retry = min(30, $retry * 2);
            }
        } while (!$this->option('once'));
        return 0;
    }
}
