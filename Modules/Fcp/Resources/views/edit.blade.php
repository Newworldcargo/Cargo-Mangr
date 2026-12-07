@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Edit FCP transaction')
@section('content')
<div class="fcp">
    @include('fcp::style')
    <a class="fcp-back-link" href="{{ route('fcp.index') }}">Transactions</a>
    <header class="fcp-header"><h1>Edit {{ \Modules\Fcp\Services\FcpLedger::transactionReference($record) }}</h1></header>
    <form method="post" action="{{ route('fcp.update', $record->id) }}" class="card">
        @csrf
        @method('PATCH')
        <input type="hidden" name="version" value="{{ $record->version }}">
        <div class="card-body">
            @if ($editableTerms)
                <input type="hidden" name="settings_version" value="{{ $settingsVersion }}">
                <div class="fcp-grid">
                    <div><label for="branch_id">Branch</label><select id="branch_id" name="branch_id" class="form-control" required>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}" @selected((int) old('branch_id', $record->branch_id) === (int) $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select></div>
                    @foreach (['client_name'=>'Client', 'supplier_name'=>'Supplier', 'supplier_phone'=>'Supplier phone', 'supplier_email'=>'Supplier email'] as $field=>$label)
                        <div>
                            <label for="{{ $field }}">{{ $label }}</label>
                            <input id="{{ $field }}" name="{{ $field }}" class="form-control" value="{{ old($field, $record->$field) }}"
                                @if(in_array($field, ['client_name','supplier_name'], true)) required maxlength="160" @elseif($field === 'supplier_phone') type="tel" maxlength="32" @else type="email" maxlength="254" @endif>
                        </div>
                    @endforeach
                    <div><label for="route">Payment route</label><select id="route" name="route" class="form-control">
                        @foreach (['China','Dubai'] as $route)<option @selected(old('route', $record->route) === $route)>{{ $route }}</option>@endforeach
                    </select></div>
                    @foreach (['currency'=>'Sending currency', 'supplier_currency'=>'Receiving currency'] as $field=>$label)
                        <div><label for="{{ $field }}">{{ $label }}</label><select id="{{ $field }}" name="{{ $field }}" class="form-control">
                            @foreach ($currencies->concat([$record->$field])->unique() as $currency)
                                <option @selected(old($field, $record->$field) === $currency)>{{ $currency }}</option>
                            @endforeach
                        </select></div>
                    @endforeach
                    <div><label for="amount_basis">Amount type</label><select id="amount_basis" name="amount_basis" class="form-control">
                        <option value="send" @selected(old('amount_basis', $basis) === 'send')>Sending amount before fees</option>
                        <option value="receive" @selected(old('amount_basis', $basis) === 'receive')>Supplier payout</option>
                    </select></div>
                    <div><label for="principal">Amount</label>
                        <input id="principal" name="principal" class="form-control" inputmode="decimal" maxlength="13" required
                            value="{{ old('principal', number_format($basis === 'receive' ? $record->supplier_amount : $record->amount, 2, '.', '')) }}">
                    </div>
                </div>
                <p class="fcp-muted mt-3">Your existing handling fee applies. A different currency pair uses the current exchange rate. Review the updated total after saving.</p>
            @else
                <p>Funding and payment details are locked. You can update the invoice reference and notes.</p>
            @endif
            <div class="fcp-grid mt-3">
                <div><label for="invoice_reference">Supplier invoice reference</label>
                    <input id="invoice_reference" name="invoice_reference" class="form-control" maxlength="100" value="{{ old('invoice_reference', $record->invoice_reference) }}">
                </div>
                <div><label for="notes">Notes</label><textarea id="notes" name="notes" class="form-control" maxlength="2000">{{ old('notes', $record->notes) }}</textarea></div>
                <div><label for="reason">Reason for editing</label><textarea id="reason" name="reason" class="form-control" minlength="5" maxlength="500" required>{{ old('reason') }}</textarea></div>
            </div>
            <div class="fcp-actions mt-3">
                <button class="btn btn-primary" type="submit">Save changes</button>
                <a class="btn btn-outline-secondary" href="{{ route('fcp.show', $record->id) }}">Cancel</a>
            </div>
        </div>
    </form>
</div>
@endsection
