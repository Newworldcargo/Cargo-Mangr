<?php

namespace Modules\Zra\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Zra\Jobs\SubmitFiscalDocument;
use Modules\Zra\Services\SubmissionWorkflow;

class DispatchSubmissions extends Command
{
    protected $signature = 'zra:dispatch {--limit=50}';
    protected $description = 'Recover interrupted fiscal submissions and dispatch sandbox outbox work';

    public function handle(SubmissionWorkflow $workflow): int
    {
        if (!config('zra.enabled') || !config('zra.submissions_enabled') || config('zra.environment') !== 'sandbox') {
            $this->info('Sandbox fiscal submissions are disabled.');
            return 0;
        }
        $connection = config('zra.queue_connection', 'database');
        if (!in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
            $this->error('Configure a durable asynchronous queue for fiscal submissions.');
            return 1;
        }
        $workflow->recoverStale();
        $limit = min(500, max(1, (int) $this->option('limit')));
        $ids = DB::table('zra_submissions')->where('state', 'queued')
            ->where(fn ($q) => $q->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinutes(5)))
            ->orderBy('id')->limit($limit)->pluck('id');
        $sent = 0;
        foreach ($ids as $id) {
            $claimed = DB::table('zra_submissions')->where('id', $id)->where('state', 'queued')
                ->where(fn ($q) => $q->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinutes(5)))
                ->update(['dispatched_at' => now()]);
            if (!$claimed) continue;
            $row = DB::table('zra_submissions')->find($id);
            $evidence = \Modules\Zra\Services\SubmissionEvidence::begin($row, 'dispatch');
            try {
                SubmitFiscalDocument::dispatch((int) $id);
            }
            catch (\Throwable $error) {
                DB::table('zra_submissions')->where('id', $id)->where('state', 'queued')->update(['last_error' => 'The queue is unavailable. The request remains saved and will be checked again in five minutes.']);
                \Modules\Zra\Services\SubmissionEvidence::finish($evidence, 'failed', 'Queue dispatch failed. Request retained; retry delayed five minutes.');
                $this->error('The queue is unavailable; submissions remain saved.');
                return 1;
            }
            \Modules\Zra\Services\SubmissionEvidence::finish($evidence, 'queued', 'Work handed to the background queue.');
            $sent++;
        }
        $this->info('Dispatched '.$sent.' fiscal submissions.');
        return 0;
    }
}
