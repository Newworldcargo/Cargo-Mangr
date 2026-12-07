{{-- Caller supplies an authorized fiscal document; never read or decrypt response data here. --}}
@if (isset($fiscalDocument) && $fiscalDocument->state === 'accepted' && !empty($fiscalDocument->sdc_id) && !empty($fiscalDocument->receipt_number))
<div class="fiscal-metadata"><strong>ZRA accepted</strong><br>SDC: {{ $fiscalDocument->sdc_id }}<br>Receipt: {{ $fiscalDocument->receipt_number }}</div>
@endif
