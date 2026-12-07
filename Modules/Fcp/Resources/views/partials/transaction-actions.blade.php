@if ($ledger->canMaintain(auth()->user(), $transaction))
    <a class="btn btn-outline-secondary btn-sm fcp-row-action" href="{{ route('fcp.edit', $transaction->id) }}"
        aria-label="Edit transaction {{ $ledger::transactionReference($transaction) }}">Edit</a>
    @if ($ledger->canChangeTerms($transaction))
        <details>
            <summary class="btn btn-outline-danger btn-sm">Delete</summary>
            <form method="post" action="{{ route('fcp.destroy', $transaction->id) }}" class="border rounded p-2 mt-2">
                @csrf
                @method('DELETE')
                <input type="hidden" name="version" value="{{ $transaction->version }}">
                <label for="fcp-delete-reason-{{ $transaction->id }}">Reason for deleting</label>
                <input id="fcp-delete-reason-{{ $transaction->id }}" name="reason" class="form-control form-control-sm" required minlength="5" maxlength="500">
                <button class="btn btn-danger btn-sm mt-2" type="submit">Confirm deletion</button>
            </form>
        </details>
    @endif
@endif
