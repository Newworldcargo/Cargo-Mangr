<script>
(() => {
    const form = document.getElementById('fcp-form');
    const { amount, receiving_amount: payout, amount_basis: basis, currency, supplier_currency: receiving, branch_id: branch, route, expected_rate: expectedRate } = form.elements;
    const stages = [...form.querySelectorAll('[data-stage]')];
    const next = form.querySelector('[data-transfer-next]');
    const back = form.querySelector('[data-transfer-back]');
    const save = form.querySelector('[type=submit]');
    const fxMessage = document.getElementById('fx-feedback');
    const payoutEquivalent = document.getElementById('fcp-payout-zmw');
    const feePercent = form.elements.fee_percent;
    const feeReason = form.elements.fee_reason;
    const feeLabel = document.getElementById('handling-fee-label');
    const defaultFeeBps = BigInt(@json((int) $settings->fee_bps));
    const rates = @json($fx['rates']);
    const baseRates = @json($baseRates);
    const scale = 1000000000000n;
    const scaledRate = value => {
        const [integer, fraction = ''] = value.split('.');
        return BigInt(integer) * scale + BigInt(fraction.padEnd(12, '0'));
    };
    const branchCurrencies = @json($branchCurrencies);
    const names = @json($currencyNames);
    const errors = @json($errors->keys());
    const whole = new Intl.NumberFormat('en-ZM');
    const fractional = cents => '.' + String(cents % 100n).padStart(2, '0');
    const money = cents => whole.format(cents / 100n) + fractional(cents);
    let stage = 0;

    function centsFor(value) {
        const [integer, fraction = ''] = value.split('.');
        return BigInt(integer) * 100n + BigInt(fraction.padEnd(2, '0'));
    }

    function display() {
        const enteredFee = feePercent?.value.trim() || '';
        const validFee = !enteredFee || (/^\d{1,3}(\.\d{1,2})?$/.test(enteredFee) && Number(enteredFee) <= 100);
        const feeBps = validFee && enteredFee ? centsFor(enteredFee) : defaultFeeBps;
        const feeFor = cents => (cents * feeBps + 5000n) / 10000n;
        feeLabel.textContent = validFee ? 'Handling fee (' + Number(feeBps) / 100 + '%)' : 'Handling fee';
        if (feePercent) {
            feePercent.required = Boolean(feeReason.value.trim());
            feePercent.setCustomValidity(validFee ? '' : 'Enter a percentage from 0 to 100 with up to two decimal places.');
            feeReason.required = Boolean(enteredFee);
            feeReason.setCustomValidity(enteredFee && feeReason.value.trim().length < 5
                ? 'Enter a reason with at least five characters.' : '');
        }

        const rate = rates[currency.value]?.[receiving.value];
        expectedRate.value = rate || '';
        fxMessage.textContent = rate
            ? '↓ Estimated rate: 1 ' + currency.value + ' = ' + rate.replace(/\.?0+$/, '') + ' ' + receiving.value
            : 'FCP exchange rate unavailable. Ask a supervisor to set it in FCP exchange rates.';
        const byPayout = basis.value === 'receive';
        const entered = byPayout ? payout : amount;
        const calculated = byPayout ? amount : payout;
        entered.required = true;
        calculated.required = false;
        entered.setCustomValidity('');
        calculated.setCustomValidity('');
        receiving.setCustomValidity(rate ? '' : fxMessage.textContent);

        for (const picker of [currency, receiving]) {
            form.querySelector('[data-currency-name="' + picker.id + '"]').textContent = names[picker.value] || '';
            const flag = picker.parentElement.querySelector('[data-currency-flag]');
            const url = picker.selectedOptions[0]?.dataset.flag;
            flag.hidden = !url;
            if (url && flag.getAttribute('src') !== url) flag.src = url;
            if (!url) flag.removeAttribute('src');
        }

        let enteredCents = 0n;
        if (/^[0-9]{1,10}(\.[0-9]{1,2})?$/.test(entered.value)) {
            enteredCents = centsFor(entered.value);
            if (!enteredCents) entered.setCustomValidity('Enter an amount greater than zero.');
        } else if (entered.value) {
            entered.setCustomValidity('Enter an amount with up to two decimal places.');
        }

        let principal = byPayout ? 0n : enteredCents;
        let total = byPayout ? 0n : principal + feeFor(principal);
        let totalInUsd;
        let calculatedValue = '';
        if (rate && enteredCents) {
            const factor = scaledRate(rate);
            let converted = (enteredCents * factor + scale / 2n) / scale;
            if (byPayout && currency.value !== receiving.value) {
                const sendingPerUsd = scaledRate(baseRates[currency.value] ?? '1');
                const receivingPerUsd = scaledRate(baseRates[receiving.value] ?? '1');
                const usd = (enteredCents * scale + receivingPerUsd / 2n) / receivingPerUsd;
                converted = (usd * sendingPerUsd + scale / 2n) / scale;
                totalInUsd = usd + feeFor(usd);
                total = (totalInUsd * sendingPerUsd + scale / 2n) / scale;
            } else if (byPayout) {
                total = converted + feeFor(converted);
            }
            const maximum = byPayout ? 999999999999n : 9999999999999999n;
            if (converted > 0n && converted <= maximum) {
                if (byPayout) principal = converted;
                calculatedValue = String(converted / 100n) + fractional(converted);
            } else {
                entered.setCustomValidity('The converted amount is outside the supported range.');
            }
        }
        calculated.value = calculatedValue;
        const zmwRate = rates[receiving.value]?.ZMW;
        const payoutCents = byPayout ? enteredCents : calculatedValue ? centsFor(calculatedValue) : 0n;
        payoutEquivalent.hidden = !payoutCents || receiving.value === 'ZMW';
        if (!payoutEquivalent.hidden) {
            payoutEquivalent.textContent = zmwRate
                ? '≈ ZMW ' + money((payoutCents * scaledRate(zmwRate) + scale / 2n) / scale) + ' before fees'
                : 'ZMW equivalent unavailable';
        }
        const hasCompleteEstimate = Boolean(principal && calculatedValue && validFee);
        for (const [id, cents] of [['transfer-amount', principal], ['handling-fee', total - principal], ['total-funds', total]]) {
            document.getElementById(id).textContent = hasCompleteEstimate ? currency.value + ' ' + money(cents) : '—';
        }
        for (const code of ['USD', 'ZMW']) {
            const output = document.getElementById('fcp-total-' + code.toLowerCase());
            output.hidden = !hasCompleteEstimate || currency.value === code;
            if (output.hidden) continue;

            const source = totalInUsd === undefined ? currency.value : 'USD';
            const sourceTotal = totalInUsd ?? total;
            const rate = source === code ? '1' : rates[source]?.[code];
            const converted = rate ? (sourceTotal * scaledRate(rate) + scale / 2n) / scale : null;
            output.textContent = converted === null ? code + ' equivalent unavailable' : '≈ ' + code + ' ' + money(converted);
        }
    }

    function show(index, focus = true) {
        stage = index;
        stages.forEach((section, position) => { section.hidden = index !== position; });
        back.hidden = index === 0;
        next.hidden = index === 2;
        save.hidden = index !== 2;
        next.textContent = index === 0 ? 'Continue to supplier' : 'Review transaction';
        if (index === 2) {
            for (const value of form.querySelectorAll('[data-review]')) {
                const field = value.dataset.review;
                const detail = field === 'branch_id' ? branch.selectedOptions[0]?.textContent
                    : field === 'receives' ? receiving.value + ' ' + money(centsFor(payout.value))
                    : form.elements[field]?.value;
                value.textContent = detail || '—';
            }
        }
        if (focus) stages[index].querySelector('h2').focus();
    }

    function check(index) {
        const invalid = [...stages[index].querySelectorAll('input, select, textarea')].find(input => input.willValidate && !input.validity.valid);
        if (!invalid) return true;
        show(index, false);
        invalid.reportValidity();
        return false;
    }

    function advance() {
        display();
        if (check(stage)) show(stage + 1);
    }

    amount.addEventListener('input', () => {
        basis.value = 'send';
        display();
    });
    payout.addEventListener('input', () => {
        basis.value = 'receive';
        display();
    });
    feePercent?.addEventListener('input', display);
    feeReason?.addEventListener('input', display);
    for (const picker of [currency, receiving]) picker.addEventListener('change', display);
    for (const input of route) {
        input.addEventListener('change', () => {
            if ([...receiving.options].some(option => option.value === input.dataset.receiving)) {
                receiving.value = input.dataset.receiving;
            }
            display();
        });
    }
    if (!@json(old('currency')) && [...currency.options].some(option => option.value === branchCurrencies[branch.value])) {
        currency.value = branchCurrencies[branch.value];
    }
    next.addEventListener('click', advance);
    back.addEventListener('click', () => show(stage - 1));
    form.addEventListener('submit', event => {
        if (stage < 2) {
            event.preventDefault();
            advance();
            return;
        }
        display();
        if (save.disabled || !check(0) || !check(1)) {
            event.preventDefault();
            return;
        }
        save.disabled = true;
    });
    window.addEventListener('pageshow', () => { save.disabled = false; });
    display();
    if (errors.length && !errors.some(field => ['amount', 'receiving_amount', 'amount_basis', 'currency', 'supplier_currency', 'expected_rate', 'route', 'fee_percent', 'fee_reason'].includes(field))) {
        show(1, false);
    }
})();
</script>
