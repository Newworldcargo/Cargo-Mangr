@if (in_array($state, ['uncertain', 'retryable'], true))
    <form method="post" action="{{ route('zra.submissions.reconcile', $submissionId) }}" class="d-inline">@csrf<button type="submit" class="btn btn-sm btn-outline-primary">Reconcile status</button></form>
@endif
@if (in_array($state, ['retryable', 'blocked'], true) && $attempts < config('zra.max_attempts', 5))
    <form method="post" action="{{ route('zra.submissions.retry', $submissionId) }}" class="d-inline">@csrf<button type="submit" class="btn btn-sm btn-outline-warning">Retry submission</button></form>
@endif
