<?php

namespace Modules\Zra\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Zra\Services\SubmissionWorkflow;

class SubmitFiscalDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 60;
    public $failOnTimeout = true;

    public function __construct(public int $submissionId)
    {
        $this->onConnection(config('zra.queue_connection', 'database'));
        $this->onQueue(config('zra.queue', 'zra'));
    }

    public function handle(SubmissionWorkflow $workflow): void
    {
        $workflow->send($this->submissionId);
    }

    public function failed(\Throwable $error): void
    {
        app(SubmissionWorkflow::class)->jobFailed($this->submissionId);
    }
}
