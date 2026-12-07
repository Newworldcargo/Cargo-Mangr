@extends('cargo::adminLte.layouts.master')
@section('pageTitle', ($entry ? 'Edit' : 'Add').' report entry')
@section('content')
@include('reports::style')
<div class="container-fluid operational-report">
    <h1>{{ $entry ? 'Edit' : 'Add' }} {{ \Modules\Reports\Services\ReportCatalogue::entryLabel($kind) }}</h1>
    <p class="text-muted">{{ $definition['title'] }}</p>
    @if($errors->any())<div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if($kind === 'contact')<p class="source-note">Record successful contacts only. Use the same customer for repeat contacts and reminders.</p>@endif
    @if($kind === 'storage')<p class="source-note">Record an existing storage bill, receipt or approved waiver. This does not collect payment or change the customer's balance.</p>@endif
    @if($kind === 'delivery')<p class="source-note">Update this entry after a retry. A delivered entry must use its completion date and include proof of delivery.</p>@endif
    <form method="post" id="report-entry-form" action="{{ $entry ? route('reports.entries.update', ['report' => $report, 'kind' => $kind, 'id' => $entry->id]) : route('reports.entries.store', ['report' => $report, 'kind' => $kind]) }}">
        @csrf
        @if($entry) @method('PUT') <input type="hidden" name="version" value="{{ $entry->version }}"> @endif
        <div class="report-entry-grid">
            <div><label for="branch_id">Branch</label><select id="branch_id" name="branch_id" class="form-control" required><option value="">Choose a branch</option>@foreach($options['branches'] as $branch)<option value="{{ $branch->id }}" {{ old('branch_id', $values['branch_id'] ?? '') == $branch->id ? 'selected' : '' }}>{{ $branch->name }}</option>@endforeach</select></div>
            @foreach($fields as $field => $spec)
            @php($value = old($field, $values[$field] ?? ''))
            <div>
                <label for="{{ $spec[1] === 'customer' ? 'customer-search' : $field }}">{{ $spec[0] }}</label>
                @if($spec[1] === 'customer')
                    <div class="customer-picker">
                        <input type="hidden" id="client_id" name="client_id" value="{{ $value }}">
                        <input type="text" id="customer-search" class="form-control" name="customer_display" value="{{ old('customer_display', $customerName) }}" autocomplete="off" placeholder="Search name, phone or email" aria-label="Customer search" aria-controls="customer-results" aria-expanded="false">
                        <div id="customer-results" class="customer-results" hidden></div>
                    </div>
                    <span id="customer-feedback" class="text-muted" role="status" aria-live="polite"></span>
                @elseif(in_array($spec[1], ['officer', 'driver', 'currency', 'select']))
                    <select id="{{ $field }}" name="{{ $field }}" class="form-control"><option value="">Choose {{ strtolower($spec[0]) }}</option>
                        @if($spec[1] === 'officer' || $spec[1] === 'driver')
                            @foreach($options[$spec[1] === 'officer' ? 'officers' : 'drivers'] as $option)<option value="{{ $option->id }}" {{ $value == $option->id ? 'selected' : '' }}>{{ $option->name }}</option>@endforeach
                        @else
                            @foreach($spec[1] === 'currency' ? $options['currencies'] : $spec[2] as $option)<option value="{{ $option }}" {{ $value === $option ? 'selected' : '' }}>{{ $option }}</option>@endforeach
                        @endif
                    </select>
                @elseif($spec[1] === 'textarea')
                    <textarea id="{{ $field }}" name="{{ $field }}" class="form-control" rows="3" maxlength="2000">{{ $value }}</textarea>
                @else
                    <input id="{{ $field }}" name="{{ $field }}" class="form-control" type="{{ $spec[1] === 'date' ? 'date' : 'text' }}" value="{{ $value }}" @if($spec[1] === 'money') inputmode="decimal" @endif @if($entry && $field === 'reference') readonly @endif>
                @endif
                @error($field)<div class="field-error">{{ $message }}</div>@enderror
            </div>
            @endforeach
        </div>
        <div class="d-flex mt-4 mb-4"><a class="btn btn-outline-secondary mr-2" href="{{ route('reports.show', ['report' => $report, 'register' => $kind]) }}">Cancel</a><button class="btn btn-primary" type="submit" id="save-entry"><i class="fas fa-save mr-1" aria-hidden="true"></i>Save entry</button></div>
    </form>
</div>
<script>
(() => {
    const form = document.getElementById('report-entry-form');
    let dirty = false;
    form.addEventListener('input', () => { dirty = true; });
    window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    form.addEventListener('submit', () => { dirty = false; document.getElementById('save-entry').disabled = true; });
    const search = document.getElementById('customer-search');
    if (!search) return;
    const id = document.getElementById('client_id'), list = document.getElementById('customer-results'), feedback = document.getElementById('customer-feedback'), branch = document.getElementById('branch_id');
    let timer, controller, generation = 0;
    const close = () => { list.hidden = true; search.setAttribute('aria-expanded', 'false'); };
    branch.addEventListener('change', () => { id.value = ''; search.value = ''; generation++; controller?.abort(); close(); });
    search.addEventListener('input', () => {
        id.value = ''; clearTimeout(timer); controller?.abort(); const current = ++generation; close();
        if (!branch.value) { feedback.textContent = 'Choose a branch first.'; return; }
        if (search.value.trim().length < 2) { feedback.textContent = ''; return; }
        feedback.textContent = 'Searching...';
        timer = setTimeout(async () => {
            controller = new AbortController();
            try {
                const url = new URL(@json(route('reports.customers', $report)));
                url.searchParams.set('q', search.value.trim()); url.searchParams.set('branch_id', branch.value);
                const response = await fetch(url, {headers: {'Accept': 'application/json'}, signal: controller.signal});
                if (!response.ok) throw new Error('search');
                const rows = await response.json(); if (current !== generation) return;
                list.replaceChildren(); feedback.textContent = rows.length ? '' : 'No matching customers in this branch.';
                rows.forEach(row => { const button = document.createElement('button'); button.type = 'button'; button.textContent = row.name + (row.responsible_mobile ? ' - ' + row.responsible_mobile : ''); button.onclick = () => { id.value = row.id; search.value = row.name; close(); feedback.textContent = 'Customer selected.'; search.focus(); }; list.append(button); });
                list.hidden = !rows.length; search.setAttribute('aria-expanded', String(!!rows.length));
            } catch (error) { if (error.name !== 'AbortError' && current === generation) feedback.textContent = 'Could not search. Please try again.'; }
        }, 250);
    });
    search.addEventListener('keydown', e => { if (e.key === 'ArrowDown' && !list.hidden) { e.preventDefault(); list.querySelector('button')?.focus(); } if(e.key === 'Escape') close(); });
    list.addEventListener('keydown', e => { if (e.key === 'ArrowDown') { e.preventDefault(); e.target.nextElementSibling?.focus(); } if (e.key === 'ArrowUp') { e.preventDefault(); (e.target.previousElementSibling || search).focus(); } if (e.key === 'Escape') { close(); search.focus(); } });
    document.addEventListener('click', e => { if (!e.target.closest('.customer-picker')) close(); });
})();
</script>
@endsection
