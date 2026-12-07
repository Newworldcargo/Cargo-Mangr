<strong>Source: recorded {{ strtolower($definition['category']) }} registers.</strong> Historical activity has not been backfilled.
@if ($report === 'customer-care') Clients are counted once per department; officer and Air/Sea counts may overlap. Unanswered contact attempts are excluded.
@elseif ($report === 'copperbelt-deliveries') Deliveries use completion dates; trips use departure dates. Each delivery reference is counted once.
@else Recorded receipts can settle older bills. Net billed is not an outstanding balance. These entries do not post payments or change invoices.
@endif
