<?php

namespace Modules\Zra\Services;

use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Services\BranchAccessService;

final class SubmissionWorkflow
{
    public function __construct(private SalesPayloadBuilder $builder, private VsdcClient $client) {}

    public function enqueue(int $documentId, int $deviceId, array $options, User $actor): int
    {
        $this->enabled();
        return DB::transaction(function () use ($documentId, $deviceId, $options, $actor) {
            $document = DB::table('zra_documents')->where('id', $documentId)->lockForUpdate()->first();
            if (!$document) throw new DomainException('Fiscal document not found.');
            $this->authorize($actor, $document);
            $device = DB::table('zra_devices')->where('id', $deviceId)->first();
            $this->device($device, $document);
            $optionsHash = hash('sha256', json_encode($this->canonical($options), JSON_THROW_ON_ERROR));
            $existing = DB::table('zra_submissions')->where('document_id', $documentId)->first();
            if ($existing) {
                if ((int) $existing->device_id !== $deviceId || !hash_equals($existing->options_hash, $optionsHash)) throw new DomainException('This document has already been queued with different details.');
                return (int) $existing->id;
            }
            if ($document->state !== 'prepared') throw new DomainException('This document cannot be queued.');
            $invoice = DB::table('billing_invoices')->where('id', $document->invoice_id)->lockForUpdate()->first();
            if (!$invoice || !in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) throw new DomainException('The invoice is no longer available for submission.');
            if ($document->kind === 'credit_note') {
                $original = DB::table('zra_submissions')->where('document_id', $document->original_id)->first();
                if (!$original || $original->state !== 'accepted' || (int) $original->device_id !== $deviceId) throw new DomainException('The credit must use the original accepted invoice device.');
            }
            $payload = $this->builder->build($document, $device, $options);
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $id = DB::table('zra_submissions')->insertGetId([
                'document_id' => $documentId, 'device_id' => $deviceId, 'created_by' => $actor->id,
                'environment' => $device->environment, 'cis_invoice_number' => $payload['cisInvcNo'],
                'endpoint' => rtrim((string) config('zra.base_url'), '/'), 'payload' => Crypt::encryptString($json),
                'payload_hash' => hash('sha256', $json), 'options_hash' => $optionsHash, 'state' => 'queued', 'attempts' => 0,
                'queued_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('zra_documents')->where('id', $documentId)->update(['state' => 'queued', 'updated_at' => now()]);
            $this->event($documentId, $actor->id, 'submission_queued');
            SubmissionEvidence::note(DB::table('zra_submissions')->find($id), 'enqueue', 'queued', 'Fixed fiscal request saved for background submission.', $actor->id);
            return (int) $id;
        }, 3);
    }

    /** A durable outbox is polled separately; no HTTP or queue dispatch inside invoice transactions. */
    public function send(int $id): void
    {
        $this->enabled();
        $submission = DB::transaction(function () use ($id) {
            $row = DB::table('zra_submissions')->where('id', $id)->lockForUpdate()->first();
            if (!$row || $row->state !== 'queued') return null;
            try {
                $this->preflight($row);
                if ((int) $row->attempts >= (int) config('zra.max_attempts', 5)) throw new DomainException('Attempt limit reached.');
            } catch (\Throwable $error) {
                $this->block($row, $error instanceof DomainException ? $error->getMessage() : null);
                return null;
            }
            DB::table('zra_submissions')->where('id', $id)->update(['state' => 'sending', 'attempts' => $row->attempts + 1, 'sent_at' => now(), 'updated_at' => now(), 'last_error' => null]);
            DB::table('zra_documents')->where('id', $row->document_id)->update(['state' => 'sending', 'updated_at' => now()]);
            $row->attempts++;
            $row->evidence_id = SubmissionEvidence::begin($row, 'send', null, $this->payload($row));
            DB::table('zra_submissions')->where('id', $id)->update(['active_evidence_id'=>$row->evidence_id]);
            return $row;
        }, 3);
        if (!$submission) return;
        try {
            $response = $this->client->exchange('sales', $this->payload($submission), $submission->evidence_id);
            if ($response['resultCd'] !== '000') {
                SubmissionEvidence::finish($submission->evidence_id, 'unconfirmed', 'The response requires an invoice status check.');
                $this->uncertain($id, 'The submission needs verification before it can be retried.', $response, $submission->evidence_id);
                return;
            }
            $this->accept($id, $response);
            SubmissionEvidence::finish($submission->evidence_id, 'accepted', 'Fiscal acceptance recorded.');
        } catch (\Throwable $error) {
            SubmissionEvidence::finish($submission->evidence_id, 'unconfirmed', 'Confirmation could not be recorded. Reconciliation is required.');
            // A connection failure can occur after ZRA commits a sale. Never resend blindly.
            $this->uncertain($id, 'Confirmation was not received. Check the invoice status before retrying.', null, $submission->evidence_id);
        }
    }

    public function reconcile(int $id, User $actor): void
    {
        $this->enabled();
        $row = DB::transaction(function () use ($id, $actor) {
            $row = DB::table('zra_submissions')->where('id', $id)->lockForUpdate()->first();
            if (!$row) throw new DomainException('Submission not found.');
            $document = DB::table('zra_documents')->find($row->document_id);
            $this->authorize($actor, $document);
            if ($row->state === 'accepted') return null;
            if (!in_array($row->state, ['uncertain', 'retryable'], true)) throw new DomainException('A status check is unavailable or already running.');
            $device = DB::table('zra_devices')->find($row->device_id);
            $this->device($device, $document);
            $this->endpoint($row);
            $this->checkPayloadIdentity($row, $device);
            $row->lookup = ['tpin'=>$device->tpin, 'bhfId'=>$device->bhf_id, 'invcSdcId'=>$device->sdc_id, 'cisInvcNo'=>$row->cis_invoice_number];
            $row->evidence_id = SubmissionEvidence::begin($row, 'lookup', $actor->id, $row->lookup);
            DB::table('zra_submissions')->where('id', $id)->update(['state'=>'checking', 'checking_at'=>now(), 'active_evidence_id'=>$row->evidence_id, 'updated_at'=>now()]);
            DB::table('zra_documents')->where('id', $row->document_id)->update(['state'=>'checking', 'updated_at'=>now()]);
            return $row;
        }, 3);
        if (!$row) return;
        try {
            $response = $this->client->exchange('invoice', $row->lookup, $row->evidence_id);
            if ($response['resultCd'] === '000') {
                $this->accept($id, $response, true);
                SubmissionEvidence::finish($row->evidence_id, 'accepted', 'Existing fiscal acceptance confirmed by lookup.');
                return;
            }
            // VSDC 1.0.11.6 returns 001 for an empty invoice lookup and 894 when
            // the upstream cannot be reached. Only an explicit lookup result can permit a retry.
            if (in_array($response['resultCd'], ['001', '930'], true)
                && in_array($response['data'] ?? null, [null, []], true) && $row->sent_at
                && Carbon::parse($row->sent_at)->addSeconds(max(300, (int) config('zra.reconciliation_delay_seconds', 300)))->isPast()) {
                DB::transaction(function () use ($id, $row, $response, $actor) {
                    $current = DB::table('zra_submissions')->where('id', $id)->lockForUpdate()->first();
                    if ($current->state !== 'checking' || (int) $current->active_evidence_id !== $row->evidence_id) return;
                    DB::table('zra_submissions')->where('id', $id)->update(['state'=>'retryable', 'last_error'=>'No matching invoice was found. An authorized retry is available.', 'response'=>Crypt::encryptString(json_encode($response, JSON_THROW_ON_ERROR)), 'updated_at'=>now()]);
                    DB::table('zra_documents')->where('id', $current->document_id)->update(['state'=>'retryable', 'updated_at'=>now()]);
                    SubmissionEvidence::finish($row->evidence_id, 'not_found', 'No matching invoice found after the waiting period.');
                    $this->event($current->document_id, $actor->id, 'not_found_reconciled');
                }, 3);
                return;
            }
            throw new DomainException('Outcome is not confirmed.');
        } catch (\Throwable $error) {
            SubmissionEvidence::finish($row->evidence_id, 'unconfirmed', 'Status check did not confirm a final outcome.');
            $this->uncertain($id, 'The outcome is still unconfirmed. Check again later.', null, $row->evidence_id);
            throw new DomainException('The outcome is still unconfirmed. Check again later.');
        }
    }

    public function retry(int $id, User $actor): void
    {
        $this->enabled();
        DB::transaction(function () use ($id, $actor) {
            $row = DB::table('zra_submissions')->where('id', $id)->lockForUpdate()->first();
            if (!$row) throw new DomainException('Submission not found.');
            $document = DB::table('zra_documents')->find($row->document_id);
            $this->authorize($actor, $document);
            if (!in_array($row->state, ['retryable', 'blocked'], true)) throw new DomainException('Reconcile this submission before retrying.');
            $this->preflight($row);
            if ((int) $row->attempts >= (int) config('zra.max_attempts', 5)) throw new DomainException('Attempt limit reached. Administrator review is required.');
            SubmissionEvidence::note($row, 'retry', 'authorized', 'Retry authorized using the existing request and invoice reference.', $actor->id);
            DB::table('zra_submissions')->where('id', $id)->update(['state' => 'queued', 'queued_at' => now(), 'dispatched_at' => null, 'last_error' => null, 'updated_at' => now()]);
            DB::table('zra_documents')->where('id', $row->document_id)->update(['state' => 'queued', 'updated_at' => now()]);
            $this->event($row->document_id, $actor->id, 'retry_authorized');
        });
    }

    public function recoverStale(): int
    {
        $count = 0;
        foreach (DB::table('zra_submissions')->where(fn ($q) => $q->where(fn ($q) => $q->where('state', 'sending')->where('sent_at', '<', now()->subMinutes(5)))->orWhere(fn ($q) => $q->where('state', 'checking')->where('checking_at', '<', now()->subMinutes(5))))->limit(500)->pluck('id') as $id) {
            $count += DB::transaction(function () use ($id) {
                $row = DB::table('zra_submissions')->where('id', $id)->lockForUpdate()->first();
                if (!$row || !in_array($row->state, ['sending', 'checking'], true)) return 0;
                $started = $row->state === 'checking' ? $row->checking_at : $row->sent_at;
                if (!$started || Carbon::parse($started)->gt(now()->subMinutes(5))) return 0;
                if ($row->active_evidence_id) SubmissionEvidence::finish((int) $row->active_evidence_id, 'interrupted', 'Worker stopped before confirmation.');
                SubmissionEvidence::note($row, 'recovery', 'unconfirmed', 'Interrupted work held for reconciliation.');
                $this->uncertain((int) $id, 'The worker stopped before confirmation. Check the invoice status before retrying.');
                return 1;
            }, 3);
        }
        return $count;
    }

    private function accept(int $id, array $body, bool $lookup = false): void
    {
        DB::transaction(function () use ($id, $body, $lookup) {
            $row = DB::table('zra_submissions')->where('id', $id)->lockForUpdate()->first();
            if (!$row) throw new DomainException('Submission not found.');
            $data = FiscalConfirmation::validate($body, $row->environment);
            $device = DB::table('zra_devices')->find($row->device_id);
            if (!$device || $data['sdcId'] !== $device->sdc_id
                || (($lookup || array_key_exists('cisInvcNo', $data)) && ($data['cisInvcNo'] ?? null) !== $row->cis_invoice_number)) {
                throw new DomainException('The fiscal confirmation belongs to another invoice or device.');
            }
            $document = DB::table('zra_documents')->where('id', $row->document_id)->lockForUpdate()->first();
            if ($row->state === 'accepted') {
                if ((string) $document->receipt_number !== (string) $data['rcptNo']) throw new DomainException('Conflicting fiscal confirmation requires review.');
                return;
            }
            // A late positive response still settles this frozen request if
            // recovery has already queued it again but the worker has not run.
            if (!in_array($row->state, ['sending', 'checking', 'uncertain', 'retryable'], true)
                && !($row->state === 'queued' && (int) $row->attempts > 0)) {
                throw new DomainException('Unexpected fiscal confirmation state.');
            }
            $encrypted = Crypt::encryptString(json_encode($body, JSON_THROW_ON_ERROR));
            DB::table('zra_submissions')->where('id', $id)->update(['state' => 'accepted', 'response' => $encrypted, 'last_error' => null, 'accepted_at' => now(), 'updated_at' => now()]);
            DB::table('zra_documents')->where('id', $document->id)->update(['state' => 'accepted', 'sdc_id' => $data['sdcId'], 'receipt_number' => (string) $data['rcptNo'], 'fiscal_response' => $encrypted, 'updated_at' => now()]);
            if ($document->kind === 'credit_note') {
                app(CreditLedger::class)->applyAccepted(DB::table('zra_documents')->find($document->id));
            }
            $this->event($document->id, $row->created_by, 'fiscal_accepted');
            SubmissionEvidence::note($row, 'confirmation', 'accepted', 'Fiscal acceptance committed to this document.');
        }, 3);
    }

    private function uncertain(int $id, string $message, ?array $body = null, ?int $evidenceId = null): void
    {
        DB::transaction(function () use ($id, $message, $body, $evidenceId) {
            $row = DB::table('zra_submissions')->where('id', $id)->lockForUpdate()->first();
            if (!$row || !in_array($row->state, ['sending', 'checking'], true)) return;
            if ($evidenceId !== null && (int) $row->active_evidence_id !== $evidenceId) return;
            DB::table('zra_submissions')->where('id', $id)->update(['state' => 'uncertain', 'last_error' => $message, 'response' => $body ? Crypt::encryptString(json_encode($body, JSON_THROW_ON_ERROR)) : null, 'updated_at' => now()]);
            DB::table('zra_documents')->where('id', $row->document_id)->update(['state' => 'uncertain', 'updated_at' => now()]);
            $this->event($row->document_id, $row->created_by, 'confirmation_uncertain');
        }, 3);
    }

    private function preflight(object $row): void
    {
        $document = DB::table('zra_documents')->find($row->document_id);
        if (!$document) throw new DomainException('Document unavailable.');
        $device = DB::table('zra_devices')->find($row->device_id);
        $this->device($device, $document);
        $invoice = DB::table('billing_invoices')->where('id', $document->invoice_id)->lockForUpdate()->first();
        if (!$invoice || !in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) throw new DomainException('Invoice unavailable.');
        $this->endpoint($row);
        $this->checkPayloadIdentity($row, $device);
    }

    private function checkPayloadIdentity(object $row, object $device): void
    {
        $payload = $this->payload($row);
        if (($payload['tpin'] ?? null) !== $device->tpin || ($payload['bhfId'] ?? null) !== $device->bhf_id
            || ($payload['cisInvcNo'] ?? null) !== $row->cis_invoice_number) {
            throw new DomainException('The stored fiscal request does not match the device or invoice reference.');
        }
    }

    private function block(object $row, ?string $reason = null): void
    {
        // Only locally defined DomainException messages enter here, never transport bodies.
        $message = $reason ? 'Not sent. '.$reason : 'Not sent. Review the invoice, device, connection settings and attempt limit before retrying.';
        DB::table('zra_submissions')->where('id', $row->id)->update(['state'=>'blocked', 'last_error'=>$message, 'updated_at'=>now()]);
        DB::table('zra_documents')->where('id', $row->document_id)->update(['state'=>'blocked', 'updated_at'=>now()]);
        SubmissionEvidence::note($row, 'preflight', 'blocked', $message);
    }

    public function jobFailed(int $id): void
    {
        DB::transaction(function () use ($id) {
            $row = DB::table('zra_submissions')->where('id', $id)->lockForUpdate()->first();
            if (!$row || $row->state === 'accepted') return;
            SubmissionEvidence::note($row, 'worker', 'failed', 'Worker failed. No automatic fiscal resend was authorized.');
            if ($row->state === 'sending') $this->uncertain($id, 'Worker stopped before confirmation. Check the invoice status.');
            elseif ($row->state === 'queued') $this->block($row);
        }, 3);
    }

    private function enabled(): void
    {
        if (!config('zra.enabled') || !config('zra.submissions_enabled') || config('zra.environment') !== 'sandbox') throw new DomainException('Sandbox submissions are not enabled. Production submissions remain disabled.');
    }

    private function device(?object $device, object $document): void
    {
        if (!$device || $device->state !== 'initialized' || !$device->sdc_id || (int) $device->branch_id !== (int) $document->branch_id || $device->environment !== config('zra.environment') || $device->environment !== $document->environment) throw new DomainException('Choose an initialized device for this branch and environment.');
    }

    private function endpoint(object $row): void
    {
        if ($row->endpoint !== rtrim((string) config('zra.base_url'), '/') || $row->environment !== config('zra.environment')) throw new DomainException('Restore the original fiscal endpoint before processing this submission.');
    }

    private function payload(object $row): array
    {
        try {
            $json = Crypt::decryptString($row->payload);
            if (!hash_equals($row->payload_hash, hash('sha256', $json))) throw new DomainException('The stored fiscal request has changed.');
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException | \JsonException $error) {
            throw new DomainException('The stored fiscal request cannot be read.');
        }
        if (!is_array($payload)) throw new DomainException('The stored fiscal request cannot be read.');
        return $payload;
    }

    private function authorize(User $actor, object $document): void
    {
        $access = app(BranchAccessService::class);
        if ($access->isTopAdmin($actor)) return;
        if (!in_array((int) $actor->role, [User::STAFF, 2, 3], true) || !$actor->can('manage-zra-documents') || !$access->canAccessBranch($actor, (int) $document->branch_id)) throw new DomainException('You do not have access to this fiscal document.');
        if ($document->kind === 'credit_note' && !$actor->can('approve-zra-credit-notes')) throw new DomainException('Credit-note approval permission is required.');
    }

    private function canonical(array $value): array
    {
        ksort($value);
        foreach ($value as &$entry) if (is_array($entry)) $entry = $this->canonical($entry);
        return $value;
    }

    private function event(int $documentId, int $actorId, string $event): void
    {
        DB::table('zra_document_events')->insert(['document_id' => $documentId, 'actor_id' => $actorId, 'event' => $event, 'created_at' => now()]);
    }
}
