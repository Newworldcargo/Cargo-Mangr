<div class="card mb-3">
    <div class="card-body">
        <form method="post" action="{{ route('shipment.team', $team) }}">
            @csrf
            <label for="team-email">Add {{ $team === 'partners' ? 'a partner' : 'a driver' }} by email</label>
            <div class="input-group">
                <input type="email" id="team-email" name="email" class="form-control" required maxlength="255" value="{{ $email ?? old('email') }}" placeholder="Enter an existing or new login email">
                <button class="btn btn-primary" name="action" value="lookup">Check account</button>
            </div>
        </form>
    </div>
</div>
