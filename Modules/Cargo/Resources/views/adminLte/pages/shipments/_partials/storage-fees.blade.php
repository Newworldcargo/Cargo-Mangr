@if ($storageQuote || $storagePayments->isNotEmpty())
    <section id="storage-fees" class="card mt-4">
        <div class="card-body">
            <h2 class="h5">Storage fees</h2>
            @if (($storageQuote['stage'] ?? null) === 'closed')
                <p class="font-weight-bold">
                    Storage stopped{{ isset($storageQuote['stopped_on']) ? ' on '.$storageQuote['stopped_on'] : '' }} ·
                    {{ ['collected' => 'Parcel collected', 'storage_paid' => 'Storage paid', 'freight_paid' => 'Freight fully paid'][$storageQuote['closed_reason'] ?? ''] ?? 'Closed' }}
                </p>
                @if (($storageQuote['closed_reason'] ?? null) === 'collected' && !empty($storageQuote['stock_present']))
                    <p class="text-warning">NWC records collection, but WMS still shows stock. The warehouse balance needs reconciliation.</p>
                @endif
            @endif
            @if (isset($storageQuote['stay_key']))
                <p class="mb-2">
                    {{ ucfirst($storageQuote['cargo_type']) }} cargo · {{ $storageQuote['warehouse'] }} ·
                    {{ $storageQuote['free_days'] }} free days · K{{ number_format($storageQuote['rate_minor'] / 100, 2) }}/day
                </p>
                <p class="mb-2">Billing starts {{ $storageQuote['billing_starts'] }} · Due {{ $storageQuote['due_on'] }} ·
                    {{ $storageQuote['billable_days'] }} billable days{{ isset($storageQuote['stopped_on']) ? ' through '.$storageQuote['stopped_on'] : '' }}</p>
                <p class="mb-2">Accrued <strong>K{{ number_format($storageQuote['fee_minor'] / 100, 2) }}</strong> ·
                    Paid <strong>K{{ number_format($storageQuote['paid_minor'] / 100, 2) }}</strong> ·
                    Balance <strong>K{{ number_format($storageQuote['outstanding_minor'] / 100, 2) }}</strong></p>
                @if (($storageQuote['freight_payment_status'] ?? null) === 'paid' && $storageQuote['stage'] !== 'closed')
                    <p class="text-muted mb-2">Freight is paid. Storage is billed separately after the free period while this parcel remains in the warehouse.</p>
                @endif
                @if ($storageQuote['legacy_review'])
                    <p class="text-warning mb-2">An earlier storage charge is on this parcel’s freight record. Review it before collecting a new storage payment.</p>
                @elseif ($canRecordStorage && $storageQuote['outstanding_minor'] > 0)
                    <form id="storage-payment-form" method="POST" action="{{ route('shipments.storage-payment.store', $shipment) }}" class="mt-3">
                        @csrf
                        <input type="hidden" name="stay_key" value="{{ $storageQuote['stay_key'] }}">
                        <input type="hidden" name="quote_date" value="{{ $storageQuote['as_of'] }}">
                        <input type="hidden" name="amount_minor" value="{{ $storageQuote['outstanding_minor'] }}">
                        <div class="d-flex flex-wrap align-items-end" style="gap: .75rem">
                            <div>
                                <label for="storage-method">Storage payment method</label>
                                <select id="storage-method" name="method" class="form-control" required>
                                    <option value="cash">Cash</option><option value="card">Card</option>
                                    <option value="bank_transfer">Bank transfer</option><option value="mobile_money">Mobile money</option>
                                </select>
                            </div>
                            <div>
                                <label for="storage-payment-reference">Payment reference</label>
                                <input id="storage-payment-reference" name="payment_reference" class="form-control" maxlength="100" required>
                            </div>
                            <button type="submit" class="btn btn-primary">Record K{{ number_format($storageQuote['outstanding_minor'] / 100, 2) }} storage payment</button>
                        </div>
                    </form>
                @endif
            @elseif (($storageQuote['stage'] ?? null) === 'review')
                <p>WMS needs to verify the parcel’s stock record or cargo type before storage can be billed.</p>
            @elseif (($storageQuote['stage'] ?? null) === 'unavailable')
                <p>The live WMS storage balance is unavailable. Try again before collecting storage payment.</p>
            @elseif (($storageQuote['stage'] ?? null) !== 'closed')
                <p>No active WMS storage balance.</p>
            @endif
            @if ($errors->storagePayment->any())
                <p class="text-danger" role="alert">{{ $errors->storagePayment->first() }}</p>
            @endif
            @foreach ($storageNotices ?? [] as $notice)
                <div class="small text-muted">Reminder · {{ ['upcoming' => 'Before billing', 'started' => 'Billing started', 'due' => 'Payment due'][$notice->milestone] }}
                    · {{ $notice->status === 'accepted' ? 'Sent' : ucfirst($notice->status ?? 'Queued') }}
                    · {{ $notice->accepted_at ?? $notice->created_at }}</div>
            @endforeach
            @foreach ($storagePayments as $payment)
                <div class="small text-muted">Receipt {{ $payment->receipt_number }} · K{{ number_format($payment->amount_minor / 100, 2) }} · Paid through {{ $payment->paid_through }}</div>
            @endforeach
        </div>
    </section>
@endif
