<?php

namespace App\Console\Commands;

use App\Services\StorageReminders;
use Illuminate\Console\Command;

class SendStorageReminders extends Command
{
    protected $signature = 'storage:reminders {--dry-run : Count eligible notices without queuing email}';

    protected $description = 'Queue storage emails for parcels currently held in WMS';

    public function handle(StorageReminders $reminders): int
    {
        $result = $reminders->run((bool) $this->option('dry-run'));
        if ($result === null) {
            $this->error('Could not verify storage milestones in WMS.');
            return 1;
        }

        $this->info('Eligible: '.$result['eligible'].'. Queued: '.$result['queued'].'.');
        return 0;
    }
}
