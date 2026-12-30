<div class="card mb-3">
    <div class="card-body">
        @isset($lookupTitle)
            <h3>{{ $lookupTitle }}</h3>
            <p class="text-muted">Enter an email to find an existing account or create a new one.</p>
        @endisset
        <form method="post" action="{{ route('shipment.team', $team) }}">
            @csrf
            <label for="team-email">@isset($lookupTitle)Email address @else Add {{ $team === 'partners' ? 'a partner' : 'a driver' }} by email @endisset</label>
            <div class="d-flex flex-column flex-sm-row align-items-sm-center gap-2">
                <input type="email" id="team-email" name="email" class="form-control" required maxlength="255" value="{{ $email ?? old('email') }}" placeholder="name@example.com">
                <button class="btn btn-primary text-nowrap" name="action" value="lookup">Check account</button>
            </div>
        </form>
    </div>
</div>
