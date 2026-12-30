<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Cargo\Services\Mobile\Dispatch;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;

class MobileDispatchOffer extends Command
{
    protected $signature = 'mobile:offer {shipment} {agentUser} {driverUser} {--position=1} {--minutes=30}';
    protected $description = 'Offer a staging dispatch queue shipment to an approved Agent and its assigned Driver';

    public function handle(Dispatch $dispatch): int
    {
        if (!StagingDeviceGrant::enabled()) return 1;
        $values = [$this->argument('shipment'), $this->argument('agentUser'), $this->argument('driverUser'),
            $this->option('position'), $this->option('minutes')];
        foreach ($values as $v) {
            if (!preg_match('/^[1-9][0-9]{0,8}$/D', $v)) {
                $this->error('Provide positive integer IDs, position and validity in minutes.');
                return 1;
            }
        }
        $this->info('Assignment '.$dispatch->offer(...array_map('intval', $values)));
        return 0;
    }
}
