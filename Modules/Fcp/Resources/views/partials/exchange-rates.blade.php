@php($baseRates = $ledger->baseRates($settings))
<form method="post" action="{{ route('fcp.settings.exchange-rates') }}" class="{{ $formClass }}">
    @csrf
    <input type="hidden" name="fx_version" value="{{ $settings->version }}">
    @if ($inDialog)
        <input type="hidden" name="from_exchange_dialog" value="1">
    @endif
    @if (!empty($onCurrenciesPage))
        <input type="hidden" name="from_currencies_page" value="1">
    @endif
    <h2 class="h5" id="{{ $formId }}-title">FCP exchange rates</h2>
    <p class="text-muted mt-2">Enter how much of each currency equals 1 USD. FCP converts through USD and uses these rates for new supplier transfers and estimates.</p>
    @if ($canEditFcpRates && !empty($onCurrenciesPage))
        <p class="text-muted">Add or edit a rate below. To remove a rate, select Remove and then save. Existing transfers retain their original rate.</p>
    @endif
    @error('fx_version') <p class="text-danger" role="alert">{{ $message }}</p> @enderror
    @error('fx_rates') <p class="text-danger" role="alert">{{ $message }}</p> @enderror
    <div class="row">
        @foreach ($exchangeCurrencies as $code)
            <div class="form-group col-12 col-sm-6 col-lg-4">
                <label for="{{ $formId }}-{{ $code }}">{{ $code }} per USD</label>
                <input id="{{ $formId }}-{{ $code }}" name="fx_rates[{{ $code }}]" inputmode="decimal" maxlength="25" class="form-control"
                    value="{{ old('fx_rates.'.$code, $baseRates[$code] ?? '') }}" placeholder="Rate required to convert"
                    @unless ($canEditFcpRates) readonly @endunless>
                @if ($canEditFcpRates && !empty($onCurrenciesPage) && isset($baseRates[$code]))
                    <button class="btn btn-link text-danger px-0 py-1" type="button" data-clear-fcp-rate="{{ $formId }}-{{ $code }}"
                        aria-label="Remove {{ $code }} rate">Remove</button>
                @endif
                @error('fx_rates.'.$code) <p class="text-danger mt-1 mb-0">{{ $message }}</p> @enderror
            </div>
        @endforeach
    </div>
    @if ($canEditFcpRates)
        <button class="btn btn-primary" type="submit">Save FCP rates</button>
    @endif
</form>
