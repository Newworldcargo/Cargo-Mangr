<?php

namespace Modules\Zra\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Cargo\Services\BranchAccessService;

/** Preparatory fiscal records only: never changes payments or claims ZRA acceptance. */
final class FiscalPreparation
{
    public function captureIssued(int $invoiceId, int $actorId): ?int
    {
        if (!config('zra.capture_enabled', false) || !app('modules')->find('Zra')?->isEnabled() || !Schema::hasTable('zra_documents')) return null;
        $actor = User::findOrFail($actorId);
        $access = app(\Modules\Billing\Services\SalesAccess::class);
        // Automatic capture is part of issuing a billing invoice. Manual fiscal
        // preparation retains its separate manage-zra-documents permission.
        if (!$access->canAct($actor, 'issue', 'invoices')) throw new DomainException('You do not have access to issue this invoice.');
        return DB::transaction(function () use ($invoiceId, $actorId, $actor, $access) {
            $query = DB::table('billing_invoices')->where('id', $invoiceId);
            $invoice = $access->scope($query, $actor, 'invoices')->lockForUpdate()->first();
            if (!$invoice) throw new DomainException('Invoice not found in your permitted branches.');
            if ($this->environment() === 'sandbox') {
                $branchName = config('zra.sandbox_branch_name');
                if ($invoice->currency !== 'ZMW' || !$branchName || !DB::table('branches')
                    ->where('id', $invoice->branch_id)->where('name', $branchName)->where('is_archived', 0)->exists()) {
                    return null;
                }
            }
            if (!$invoice->issued_at || (int) $invoice->issued_by !== $actorId
                || !in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) {
                throw new DomainException('Automatic capture requires an invoice issued by this actor.');
            }
            $source = 'billing:invoice:'.$invoiceId;
            if (Schema::hasColumn('zra_documents', 'environment')) $source .= ':'.$this->environment();
            $existing = DB::table('zra_documents')->where('source_key', $source)->first();
            if ($existing) return (int) $existing->id;
            $items = DB::table('billing_invoice_items')->where('invoice_id', $invoiceId)->orderBy('position')->get()->map(fn ($line) => (array) $line)->all();
            if (!$items || array_sum(array_column($items, 'total_minor')) !== (int) $invoice->total_minor
                || array_sum(array_column($items, 'tax_minor')) !== (int) $invoice->tax_minor) {
                throw new DomainException('Invoice lines and totals do not agree.');
            }
            return $this->insert($invoiceId, (int) $invoice->branch_id, $actor, (string) Str::uuid(), $source,
                'invoice', ['invoice' => (array) $invoice, 'items' => $items], $invoice->currency,
                (int) $invoice->total_minor, (int) $invoice->tax_minor);
        }, 3);
    }

    public function invoice(int $invoiceId, string $requestKey, User $actor): int
    {
        $this->key($requestKey);
        return DB::transaction(function () use ($invoiceId, $requestKey, $actor) {
            $invoice = DB::table('billing_invoices')->where('id', $invoiceId)->lockForUpdate()->first();
            if (!$invoice) throw new DomainException('Invoice not found.');
            $this->authorize($actor, (int) $invoice->branch_id);
            if (!$invoice->issued_at || !in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)) throw new DomainException('Only issued invoices can be prepared for ZRA.');
            $source = 'billing:invoice:'.$invoiceId;
            if (Schema::hasColumn('zra_documents', 'environment')) $source .= ':'.$this->environment();
            $existing = DB::table('zra_documents')->where('source_key', $source)->first();
            $this->unusedKey($requestKey, $source);
            if ($existing) return (int) $existing->id;
            $items = DB::table('billing_invoice_items')->where('invoice_id', $invoiceId)->orderBy('position')->get()->map(fn ($line) => (array) $line)->all();
            if (!$items || array_sum(array_column($items, 'total_minor')) !== (int) $invoice->total_minor || array_sum(array_column($items, 'tax_minor')) !== (int) $invoice->tax_minor) throw new DomainException('Invoice lines and totals do not agree.');
            $snapshot = ['invoice' => (array) $invoice, 'items' => $items];
            return $this->insert($invoiceId, (int) $invoice->branch_id, $actor, $requestKey, $source, 'invoice', $snapshot, $invoice->currency, (int) $invoice->total_minor, (int) $invoice->tax_minor);
        }, 3);
    }

    /** Amount-based credit requests use original tax allocations, not current rates. */
    public function credit(int $originalId, array $lineAmounts, string $reason, string $requestKey, User $actor): int
    {
        $this->key($requestKey);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000 || !$lineAmounts) throw new DomainException('Select credit amounts and provide a reason.');
        foreach ($lineAmounts as $id => $amount) {
            if (!ctype_digit((string) $id) || !is_int($amount) || $amount <= 0 || $amount > 100000000000) throw new DomainException('Credit amounts must be positive integer minor units.');
        }
        ksort($lineAmounts);
        return DB::transaction(function () use ($originalId, $lineAmounts, $reason, $requestKey, $actor) {
            $original = DB::table('zra_documents')->where('id', $originalId)->lockForUpdate()->first();
            if (!$original) throw new DomainException('Original invoice not found.');
            if (($original->environment ?? 'sandbox') !== $this->environment()) throw new DomainException('The original invoice belongs to another fiscal environment.');
            $this->authorize($actor, (int) $original->branch_id);
            if ($original->kind !== 'invoice' || $original->state !== 'accepted' || !$original->sdc_id || !$original->receipt_number) throw new DomainException('The original invoice must be accepted by ZRA before preparing its credit note.');
            $source = 'billing:credit:'.$requestKey;
            $this->unusedKey($requestKey, $source);
            $existing = DB::table('zra_documents')->where('request_key', $requestKey)->first();
            if ($existing) {
                $saved = $this->snapshot($existing);
                if ((int) $existing->original_id !== $originalId || $saved['requested_amounts'] != $lineAmounts || $existing->reason !== $reason) throw new DomainException('This request identifier was already used with different details.');
                return (int) $existing->id;
            }
            $snapshot = $this->snapshot($original);
            $items = collect($snapshot['items'])->keyBy('id');
            $used = [];
            // Locking the original serializes reservations, including simultaneous requests.
            foreach (DB::table('zra_documents')->where('original_id', $originalId)->where('kind', 'credit_note')->where('state', '!=', 'cancelled')->get() as $credit) {
                foreach ($this->snapshot($credit)['items'] as $line) {
                    $id = $line['original_item_id'];
                    $used[$id]['total'] = ($used[$id]['total'] ?? 0) + $line['total_minor'];
                    $used[$id]['tax'] = ($used[$id]['tax'] ?? 0) + $line['tax_minor'];
                }
            }
            $lines = [];
            foreach ($lineAmounts as $id => $amount) {
                $line = $items->get($id);
                if (!$line) throw new DomainException('A selected line is not on the original invoice.');
                $prior = $used[$id]['total'] ?? 0;
                $total = (int) $line['total_minor'];
                if ($total <= 0 || $amount > $total - $prior) throw new DomainException('The credit exceeds the remaining original line value.');
                // Cumulative rounding guarantees a final full credit exactly reverses the original tax.
                $tax = $this->proportion((int) $line['tax_minor'], $prior + $amount, $total) - ($used[$id]['tax'] ?? 0);
                $lines[] = ['original_item_id' => (int) $id, 'description' => $line['description'], 'tax_category' => $line['tax_category'] ?? null,
                    'tax_basis_points' => $line['tax_basis_points'], 'total_minor' => $amount, 'tax_minor' => $tax, 'net_minor' => $amount - $tax];
            }
            $creditSnapshot = ['original_document_id' => $originalId, 'original_sdc_id' => $original->sdc_id, 'original_receipt_number' => $original->receipt_number,
                'requested_amounts' => $lineAmounts, 'items' => $lines, 'reason' => $reason];
            return $this->insert((int) $original->invoice_id, (int) $original->branch_id, $actor, $requestKey, $source, 'credit_note', $creditSnapshot,
                $original->currency, array_sum(array_column($lines, 'total_minor')), array_sum(array_column($lines, 'tax_minor')), $originalId, $reason);
        }, 3);
    }

    private function proportion(int $tax, int $part, int $whole): int
    {
        // Avoid multiplying two potentially large money values (signed 64-bit overflow).
        $value = 0; $remainder = 0; $quotient = intdiv($tax, $whole); $fraction = $tax % $whole;
        while ($part > 0) {
            if ($part % 2) {
                $value += $quotient;
                $remainder += $fraction;
                if ($remainder >= $whole) { $value++; $remainder -= $whole; }
            }
            $part = intdiv($part, 2);
            if ($part) {
                $quotient *= 2; $fraction *= 2;
                if ($fraction >= $whole) { $quotient++; $fraction -= $whole; }
            }
        }
        return $value + ($remainder * 2 >= $whole ? 1 : 0);
    }

    public function snapshot(object $document): array
    {
        try {
            $json = Crypt::decryptString($document->snapshot);
            if (!hash_equals($document->fingerprint, hash('sha256', $json))) {
                throw new DomainException('Fiscal snapshot fingerprint mismatch.');
            }
            $snapshot = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException | \JsonException $error) {
            throw new DomainException('The saved fiscal document cannot be read.');
        }
        if (!is_array($snapshot['items'] ?? null)) throw new DomainException('The saved fiscal document has no line items.');
        return $snapshot;
    }

    public function cancelCredit(int $documentId, User $actor): void
    {
        $document = DB::table('zra_documents')->find($documentId);
        if (!$document || $document->kind !== 'credit_note') throw new DomainException('Credit request not found.');
        $this->authorize($actor, (int) $document->branch_id);
        DB::transaction(function () use ($document, $actor) {
            $original = DB::table('zra_documents')->where('id', $document->original_id)->lockForUpdate()->first();
            $credit = DB::table('zra_documents')->where('id', $document->id)->lockForUpdate()->first();
            if ($credit->state === 'cancelled') return;
            if ($credit->state !== 'prepared') throw new DomainException('Only a credit request that has never been queued can be cancelled.');
            if (!$original) throw new DomainException('Original invoice not found.');
            $affected = array_column($this->snapshot($credit)['items'], null, 'original_item_id');
            $originalItems = array_column($this->snapshot($original)['items'], null, 'id');
            $used = [];
            $otherCredits = DB::table('zra_documents')->where('original_id', $original->id)
                ->where('kind', 'credit_note')->where('id', '<>', $credit->id)->where('state', '<>', 'cancelled')->orderBy('id')->get();
            foreach ($otherCredits as $other) {
                foreach ($this->snapshot($other)['items'] as $line) {
                    $id = $line['original_item_id'];
                    if (!isset($affected[$id])) continue;
                    $total = ($used[$id]['total'] ?? 0) + $line['total_minor'];
                    $tax = ($used[$id]['tax'] ?? 0) + $line['tax_minor'];
                    if ($other->id > $credit->id && $tax !== $this->proportion($originalItems[$id]['tax_minor'], $total, $originalItems[$id]['total_minor'])) {
                        throw new DomainException('A later credit uses this tax allocation. Resolve the later credit before cancelling this one.');
                    }
                    $used[$id] = ['total' => $total, 'tax' => $tax];
                }
            }
            DB::table('zra_documents')->where('id', $credit->id)->update(['state' => 'cancelled', 'updated_at' => now()]);
            DB::table('zra_document_events')->insert(['document_id' => $credit->id, 'actor_id' => $actor->id, 'event' => 'credit_cancelled', 'created_at' => now()]);
        }, 3);
    }

    private function environment(): string
    {
        $environment = config('zra.environment', 'sandbox');
        if (!in_array($environment, ['sandbox', 'production'], true)) throw new DomainException('Invalid fiscal environment.');
        return $environment;
    }

    private function insert(int $invoice, int $branch, User $actor, string $key, string $source, string $kind, array $snapshot, string $currency, int $total, int $tax, ?int $original = null, ?string $reason = null): int
    {
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $record = [
            'invoice_id' => $invoice, 'branch_id' => $branch, 'created_by' => $actor->id, 'request_key' => $key, 'source_key' => $source,
            'kind' => $kind, 'state' => 'prepared', 'fingerprint' => hash('sha256', $json), 'snapshot' => Crypt::encryptString($json),
            'currency' => $currency, 'total_minor' => $total, 'tax_minor' => $tax, 'original_id' => $original, 'reason' => $reason,
            'created_at' => now(), 'updated_at' => now(),
        ];
        if (Schema::hasColumn('zra_documents', 'environment')) $record['environment'] = $this->environment();
        $id = DB::table('zra_documents')->insertGetId($record);
        DB::table('zra_document_events')->insert(['document_id' => $id, 'actor_id' => $actor->id, 'event' => $kind.'_prepared', 'created_at' => now()]);
        return (int) $id;
    }

    private function authorize(User $actor, int $branch): void
    {
        $access = app(BranchAccessService::class);
        if (!$access->isTopAdmin($actor) && (!in_array((int) $actor->role, [User::STAFF, 2, 3], true) || !$actor->can('manage-zra-documents') || !$access->canAccessBranch($actor, $branch))) throw new DomainException('You do not have access to prepare fiscal documents for this branch.');
    }

    private function unusedKey(string $key, string $source): void
    {
        $existing = DB::table('zra_documents')->where('request_key', $key)->first();
        if ($existing && $existing->source_key !== $source) throw new DomainException('This request identifier belongs to another document.');
    }

    private function key(string $key): void
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $key)) throw new DomainException('A valid request identifier is required.');
    }
}
