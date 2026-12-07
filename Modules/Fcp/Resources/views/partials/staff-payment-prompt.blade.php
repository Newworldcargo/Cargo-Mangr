<style>
.fcp .fcp-payment-dialog { width: min(640px, calc(100% - 24px)); }
.fcp .fcp-payment-dialog [hidden] { display: none !important; }
.fcp .fcp-payment-networks { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.fcp .fcp-payment-networks label { display: flex; align-items: center; justify-content: center; gap: 6px; min-height: 46px; margin: 0; cursor: pointer; }
.fcp .fcp-payment-networks label:has(input:checked) { border-color: #012642; background: #edf4f8; color: #012642; }
.fcp .fcp-payment-close { min-width: 44px; min-height: 44px; }
.fcp .fcp-payment-actions { display: flex; flex-wrap: wrap; gap: 8px; }
@media (max-width: 480px) { .fcp .fcp-payment-actions > * { width: 100%; } }
</style>
<dialog class="fcp-contact-dialog fcp-payment-dialog" id="fcp-mobile-payment" aria-labelledby="fcp-mobile-payment-title">
    <header class="d-flex align-items-start justify-content-between">
        <div>
            <h2 id="fcp-mobile-payment-title">Collect mobile money</h2>
            <p class="fcp-note mb-3">The customer enters their PIN on their own phone.</p>
        </div>
        <button type="button" class="btn fcp-payment-close" aria-label="Close payment prompt" data-close>
            <i class="fas fa-times" aria-hidden="true"></i>
        </button>
    </header>
    <div class="fcp-total mb-3">
        <span>Total to collect, including fees</span><br>
        <strong data-amount>{{ $quote['currency'] }} {{ number_format($quote['total'], 2) }}</strong>
    </div>
    <p class="fcp-note mb-3" role="status" data-status></p>
    <p class="alert alert-danger" role="alert" data-error hidden></p>
    <form action="{{ route('fcp.customer-requests.mobile-money.start', $record->id, false) }}" method="post" hidden>
        @csrf
        <fieldset class="mb-3">
            <legend class="h6 mb-2">Customer’s mobile network</legend>
            <div class="fcp-payment-networks">
                @foreach (['mtn' => 'MTN', 'airtel' => 'Airtel', 'zamtel' => 'Zamtel'] as $value => $name)
                    <label class="btn btn-outline-secondary">
                        <input type="radio" name="network" value="{{ $value }}" required> {{ $name }}
                    </label>
                @endforeach
            </div>
        </fieldset>
        <label for="fcp-payer-number">Customer’s mobile number</label>
        <input id="fcp-payer-number" name="phone" class="form-control mb-3" type="tel" inputmode="numeric"
            pattern="0[79][0-9]{8}" minlength="10" maxlength="10" placeholder="0971234567" autocomplete="off"
            title="Enter a 10-digit mobile number starting with 07 or 09" required>
        <div class="fcp-payment-actions">
            <button class="btn btn-primary" type="submit">Send payment prompt</button>
        </div>
    </form>
    <div class="fcp-payment-actions">
        <button class="btn btn-outline-secondary" type="button" data-check hidden>Check payment status</button>
        <a class="btn btn-primary" data-transaction hidden>Open funded transaction</a>
    </div>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('fcp-mobile-payment');
    const opener = document.getElementById('fcp-open-mobile-payment');
    const form = dialog.querySelector('form');
    const submit = form.querySelector('[type=submit]');
    const status = dialog.querySelector('[data-status]');
    const error = dialog.querySelector('[data-error]');
    const check = dialog.querySelector('[data-check]');
    const transaction = dialog.querySelector('[data-transaction]');
    const requestState = document.getElementById('fcp-request-state');
    const labels = {
        processing: 'Waiting for payment confirmation. Ask the customer to check their phone.',
        requires_action: 'Waiting for the customer to approve the payment.',
        failed: 'The payment did not go through. You can send a new prompt.',
        review: 'Finance needs to check this payment before another prompt can be sent.',
        succeeded: 'Payment confirmed. The transfer is ready in FCP Transactions.',
    };
    const requestLabels = {
        processing: 'Checking online payment',
        requires_action: 'Checking online payment',
        failed: 'Payment failed',
        review: 'Payment needs review',
        succeeded: 'Funds confirmed',
    };
    let timer, quoteToken, requestKey, busy = false;

    function showError(message) {
        error.textContent = message;
        error.hidden = !message;
    }

    function render(result) {
        quoteToken = result.quote?.token;
        if (result.quote) {
            const amount = Number(result.quote.total).toLocaleString('en-ZM', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            dialog.querySelector('[data-amount]').textContent = result.quote.currency + ' ' + amount;
        }
        if (result.status === 'failed') requestKey = undefined;
        const pending = ['processing', 'requires_action'].includes(result.status);
        status.textContent = labels[result.status] || (result.canStart ? '' : 'A payment prompt is currently unavailable for this request.');
        form.hidden = !result.canStart;
        check.hidden = !pending;
        transaction.hidden = !result.transactionUrl;
        if (result.transactionUrl) transaction.href = result.transactionUrl;
        if (requestLabels[result.status]) requestState.textContent = requestLabels[result.status];
        opener.querySelector('span').textContent = result.status === 'succeeded' ? 'View payment confirmation'
            : result.canStart ? 'Send mobile money prompt' : 'Check payment status';
        if (pending && dialog.open) timer = setTimeout(() => update(), 6500);
    }

    async function update(payload) {
        if (busy) return;
        busy = true;
        clearTimeout(timer);
        submit.disabled = true;
        check.disabled = true;
        showError('');
        if (payload) status.textContent = 'Sending payment prompt…';
        try {
            const response = await fetch(form.action, {
                method: payload ? 'POST' : 'GET',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value},
                body: payload ? JSON.stringify(payload) : undefined,
                cache: 'no-store',
            });
            const result = await response.json();
            if (response.status === 422) {
                showError(Object.values(result.errors || {})[0]?.[0] || 'Review the payment details and try again.');
                if (result.errors?.quoteToken) {
                    form.hidden = true;
                    check.hidden = false;
                }
                status.textContent = '';
                return;
            }
            if (!response.ok) throw new Error('Payment status unavailable');
            render(result);
        } catch {
            status.textContent = '';
            form.hidden = true;
            check.hidden = false;
            showError('Could not confirm the payment status. Check again before sending another prompt.');
        } finally {
            busy = false;
            submit.disabled = false;
            check.disabled = false;
        }
    }

    opener.addEventListener('click', () => {
        dialog.showModal();
        if (!busy) {
            form.hidden = true;
            status.textContent = 'Checking payment status…';
            update();
        }
    });
    dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => clearTimeout(timer));
    check.addEventListener('click', () => update());
    form.addEventListener('submit', event => {
        event.preventDefault();
        requestKey ||= crypto.randomUUID();
        update({phone: form.elements.phone.value, network: form.elements.network.value, idempotencyKey: requestKey, quoteToken});
    });
})();
</script>
