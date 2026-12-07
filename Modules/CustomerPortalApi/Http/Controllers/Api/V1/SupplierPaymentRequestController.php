<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Fcp\Services\FcpDepositProof;
use Modules\Fcp\Services\FcpCustomerRequests;
use Modules\Fcp\Services\FcpFunding;
use Modules\Fcp\Services\FcpLedger;
use Modules\Fcp\Services\FcpOnlinePayments;
use Modules\CustomerPortalApi\Services\LipilaGateway;

class SupplierPaymentRequestController extends PortalController
{
    public function index(Request $request)
    {
        $clientId = $this->customerContext->requireClient()->id;
        $requests = DB::table('fcp_customer_requests')
            ->where('client_id', $clientId)
            ->whereNull('funded_transaction_id')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(25)
            ->get(['id', 'supplier_name', 'route', 'currency', 'supplier_currency', 'amount', 'created_at', 'payment_method'])
            ->map(fn ($record) => $this->present($record));

        $transfers = FcpLedger::activeTransactions()
            ->where('client_id', $clientId)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(25)
            ->get(['id', 'supplier_name', 'route', 'currency', 'supplier_currency', 'total_funds', 'status', 'created_at', 'funding_method', 'funded_at'])
            ->map(fn ($record) => $this->presentTransfer($record));

        return $this->success($request, $requests->concat($transfers)
            ->sortByDesc('createdAt')->take(25)->values());
    }

    public function show(Request $request, string $reference, FcpFunding $funding, FcpOnlinePayments $online)
    {
        $clientId = $this->customerContext->requireClient()->id;
        $isRequest = str_starts_with($reference, 'FCP-R-');
        $id = substr($reference, $isRequest ? 6 : 4);
        $record = ($isRequest ? DB::table('fcp_customer_requests') : FcpLedger::activeTransactions())
            ->where('client_id', $clientId)
            ->where('id', $id)
            ->first();

        if (!$record) {
            return $this->problem($request, 'NOT_FOUND', 'Supplier payment not found.', 404);
        }

        $source = $isRequest ? $record : null;
        if ($source?->funded_transaction_id) {
            $record = FcpLedger::activeTransactions()->where('client_id', $clientId)->where('id', $source->funded_transaction_id)->first();
            abort_unless($record, 404);
        }
        $unfunded = $isRequest && !$source->funded_transaction_id;
        $attempt = $unfunded ? $online->latest($source->id) : null;
        $quote = $unfunded ? $online->quote($source, $attempt) : null;
        $details = $unfunded ? $this->present($source) : $this->presentTransfer($record);
        return $this->success($request, array_merge($details, [
            'invoiceReference' => $record->invoice_reference,
            'supplierEmail' => $record->supplier_email ?? $source->supplier_email ?? null,
            'supplierPhone' => $record->supplier_phone,
            'depositProofName' => $source->deposit_proof_name ?? null,
            'quote' => $unfunded ? $funding->display($source, $quote) : null,
            'paymentMethods' => $unfunded ? $online->methods($source, $quote) : [],
            'payment' => $online->present($attempt),
        ]));
    }

    private function ownedRequest(string $reference): object
    {
        $clientId = $this->customerContext->requireClient()->id;
        $record = DB::table('fcp_customer_requests')->where('client_id', $clientId)->where('id', substr($reference, 6))->first();
        abort_unless($record, 404, 'Supplier payment not found.');
        return $record;
    }

    public function paymentStatus(Request $request, string $reference, FcpOnlinePayments $online)
    {
        $record = $this->ownedRequest($reference);
        $attempt = $online->latest($record->id);
        if ($attempt && in_array($attempt->status, FcpOnlinePayments::PENDING, true)) {
            try {
                $attempt = $online->refresh($attempt);
            } catch (\Throwable $e) {
                Log::warning('Supplier payment status lookup deferred.', ['reference' => $attempt->reference, 'error' => get_class($e)]);
            }
        }
        return $this->success($request, $online->present($attempt));
    }

    public function makePayment(Request $request, string $reference, FcpOnlinePayments $online)
    {
        $record = $this->ownedRequest($reference);
        $request->merge(['phone' => LipilaGateway::normalizePhone($request->input('phone'))]);
        $rules = [
            'method' => 'required|in:mobile-money,card',
            'idempotencyKey' => 'required|uuid',
            'quoteToken' => 'required|alpha_num|size:64',
        ] + LipilaGateway::collectionInputRules($request->input('method') === 'card' ? 'card' : 'mobile-money');

        try {
            $attempt = $online->start($record, $request->validate($rules));
            return $this->success($request, $online->present($attempt));
        } catch (ValidationException $exception) {
            return $this->problem($request, 'VALIDATION_FAILED', $exception->getMessage(), 422, $exception->errors());
        }
    }

    public function suppliers(Request $request)
    {
        $clientId = $this->customerContext->requireClient()->id;

        // Keep each distinct supplier contact and use its most recently submitted details.
        $recentContacts = DB::table('fcp_customer_requests')
            ->where('client_id', $clientId)
            ->groupByRaw("LOWER(TRIM(supplier_name)), LOWER(TRIM(COALESCE(supplier_email, '')))")
            ->selectRaw('COALESCE(MAX(CASE WHEN supplier_phone IS NOT NULL THEN id END), MAX(id))');

        $suppliers = DB::table('fcp_customer_requests')
            ->where('client_id', $clientId)
            ->whereIn('id', $recentContacts)
            ->orderByDesc('id')
            ->limit(100)
            ->get(['id', 'supplier_name', 'supplier_email', 'supplier_phone'])
            ->map(fn ($record) => [
                'id' => (string) $record->id,
                'name' => $record->supplier_name,
                'email' => $record->supplier_email,
                'phone' => $record->supplier_phone,
            ]);

        return $this->success($request, $suppliers);
    }

    public function store(Request $request, FcpFunding $funding)
    {
        $validator = Validator::make($request->all(), [
            'submission_key' => ['required', 'uuid'],
            'supplier_name' => ['required', 'string', 'max:160'],
            'supplier_email' => ['nullable', 'email', 'max:254'],
            'supplier_phone' => ['bail', 'nullable', 'string', 'max:32',
                function ($attribute, $value, $fail) {
                    if (!preg_match('/^\+[1-9][0-9]{7,14}$/D', preg_replace('/[ ()-]/', '', $value))) {
                        $fail('Enter a valid supplier phone number with its country code.');
                    }
                }],
            'invoice_reference' => ['required', 'string', 'max:100'],
            'route' => ['required', Rule::in(['Dubai', 'China'])],
            'currency' => ['required', Rule::in(FcpCustomerRequests::CURRENCIES)],
            'supplier_currency' => ['required', Rule::in(FcpCustomerRequests::CURRENCIES)],
            'amount' => ['required', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/D', 'numeric', 'min:0.01'],
            'payment_method' => ['nullable', 'string', Rule::in(array_keys(FcpCustomerRequests::PAYMENT_METHODS))],
            'notes' => ['nullable', 'string', 'max:600'],
        ] + FcpDepositProof::rules());
        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please check the request details.', 422, $validator->errors()->toArray());
        }

        $client = $this->customerContext->requireClient();
        $data = $validator->validated();
        try {
            $proof = $this->depositProof($data, $data['payment_method'] ?? null);
        } catch (ValidationException $exception) {
            return $this->invalidProof($request, $exception);
        }
        unset($data['deposit_proof']);
        $data['amount'] = bcadd($data['amount'], '0', 2);
        $data['supplier_email'] = $data['supplier_email'] ?? null;
        // Older clients and retries may omit a supplier phone.
        if (isset($data['supplier_phone'])) {
            $data['supplier_phone'] = preg_replace('/[ ()-]/', '', $data['supplier_phone']);
        } else {
            unset($data['supplier_phone']);
        }
        $data['notes'] = $data['notes'] ?? null;
        // Keep the original fingerprint for requests submitted before this field existed.
        if (!isset($data['payment_method'])) {
            unset($data['payment_method']);
        }
        $fingerprintData = $proof ? $data + ['proof_name' => $proof->name, 'proof_hash' => $proof->hash] : $data;
        $fingerprint = hash('sha256', json_encode($fingerprintData, JSON_THROW_ON_ERROR));

        $record = DB::transaction(function () use ($data, $client, $fingerprint, $proof, $funding) {
            $now = now();
            DB::table('fcp_customer_requests')->upsert(
                [array_merge($data, [
                    'client_id' => $client->id,
                    'branch_id' => $client->branch_id ?: null,
                    'fingerprint' => $fingerprint,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])],
                ['client_id', 'submission_key'],
                ['submission_key']
            );
            $record = DB::table('fcp_customer_requests')->where('client_id', $client->id)
                ->where('submission_key', $data['submission_key'])->lockForUpdate()->first();

            if ($proof && hash_equals($record->fingerprint, $fingerprint) && !$record->deposit_proof_path) {
                $funding->fixDepositQuote($record);
                $proof->attachTo($record);
            }

            return $record;
        });

        if (!hash_equals($record->fingerprint, $fingerprint)) {
            return $this->problem($request, 'REQUEST_ALREADY_SUBMITTED', 'This request was already submitted. Check your recent requests before starting another.', 409);
        }

        return $this->success($request, $this->present($record) + [
            'depositProofName' => $record->deposit_proof_name, 'supplierPhone' => $record->supplier_phone,
        ], 201);
    }

    public function attachDepositProof(Request $request, string $reference, FcpFunding $funding)
    {
        $clientId = $this->customerContext->requireClient()->id;
        $validator = Validator::make($request->all(), [
            'deposit_proof' => ['required', 'array:name,data'],
            'quote_token' => ['nullable', 'alpha_num', 'size:64'],
        ] + FcpDepositProof::rules());
        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please check the deposit receipt.', 422, $validator->errors()->toArray());
        }

        try {
            return DB::transaction(function () use ($request, $reference, $clientId, $validator, $funding) {
                $record = DB::table('fcp_customer_requests')
                    ->where('client_id', $clientId)->where('id', substr($reference, 6))
                    ->lockForUpdate()->first();
                if (!$record) {
                    return $this->problem($request, 'NOT_FOUND', 'Supplier payment not found.', 404);
                }

                $proof = $this->depositProof($validator->validated(), $record->payment_method);
                if ($record->deposit_proof_path && !$proof->matches($record)) {
                    return $this->problem($request, 'DEPOSIT_PROOF_ALREADY_ATTACHED', 'A deposit receipt has already been attached to this request.', 409);
                }
                if (!$record->deposit_proof_path) {
                    abort_if($record->funded_transaction_id, 409, 'This deposit has already been confirmed.');
                    if ($request->filled('quote_token')) {
                        $quote = $funding->quote($record);
                        if (!$quote || !hash_equals($funding->token($record, $quote), $request->input('quote_token'))) {
                            throw ValidationException::withMessages(['quote_token' => 'The quote changed. Review the new total before sending proof.']);
                        }
                    }
                    $funding->fixDepositQuote($record);
                    $proof->attachTo($record);
                }

                return $this->success($request, ['depositProofName' => $record->deposit_proof_name]);
            });
        } catch (ValidationException $exception) {
            return $this->invalidProof($request, $exception);
        }
    }

    private function depositProof(array $data, ?string $method): ?FcpDepositProof
    {
        if (!isset($data['deposit_proof'])) {
            return null;
        }
        if (!in_array($method, FcpDepositProof::METHODS, true)) {
            throw ValidationException::withMessages(['deposit_proof' => 'A deposit receipt can only be attached to a manual deposit.']);
        }
        return FcpDepositProof::fromUpload($data['deposit_proof']);
    }

    private function invalidProof(Request $request, ValidationException $exception)
    {
        return $this->problem($request, 'VALIDATION_FAILED', $exception->getMessage(), 422, $exception->errors());
    }

    private function presentTransfer($record): array
    {
        return [
            'reference' => 'FCP-'.$record->id,
            'supplierName' => $record->supplier_name,
            'route' => $record->route,
            'currency' => $record->currency,
            'receivingCurrency' => $record->supplier_currency,
            'amount' => bcadd((string) $record->total_funds, '0', 2),
            'fundingConfirmed' => (bool) $record->funded_at,
            'paymentMethod' => $record->funding_method,
            'status' => $record->status === 'paid' ? 'paid' : 'pending_confirmation',
            'createdAt' => Carbon::parse($record->created_at)->toIso8601String(),
        ];
    }

    private function present($record): array
    {
        return [
            'reference' => 'FCP-R-'.$record->id,
            'supplierName' => $record->supplier_name,
            'route' => $record->route,
            'currency' => $record->currency,
            'receivingCurrency' => $record->supplier_currency,
            'createdAt' => Carbon::parse($record->created_at)->toIso8601String(),
            'amount' => bcadd((string) $record->amount, '0', 2),
            'status' => 'under_review',
            'paymentMethod' => $record->payment_method,
        ];
    }
}
