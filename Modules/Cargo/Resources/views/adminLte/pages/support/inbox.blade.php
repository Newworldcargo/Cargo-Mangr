@extends('cargo::adminLte.layouts.master')
@section('pageTitle', 'Customer support')
@section('content')
<div class="container-fluid">
    <div class="row">
        <aside class="col-lg-4">
            <h4>Customer requests</h4>
            <div class="list-group mb-3">
                @forelse ($cases as $entry)
                    <a class="list-group-item list-group-item-action {{ $active?->id === $entry->id ? 'active' : '' }}" href="{{ route('cargo.support.inbox', $entry->id) }}">
                        <strong>#{{ $entry->id }} &middot; {{ $entry->subject }}</strong><br>
                        {{ $entry->shipment_number }} &middot; {{ str_replace('_',' ', $entry->status) }}
                        <small class="d-block">{{ $entry->updated_at?->diffForHumans() }}</small>
                    </a>
                @empty
                    <p>No requests yet.</p>
                @endforelse
            </div>
            {{ $cases->links() }}
        </aside>
        @if ($active)
        <section class="col-lg-8">
            <div class="card p-4" style="overflow-wrap:anywhere">
                <h4>#{{ $active->id }} &middot; {{ $active->subject }}</h4>
                <p>{{ $active->shipment_number }}</p>
                <strong>Customer &middot; {{ $active->created_at }}</strong>
                <p style="white-space:pre-wrap">{{ $active->message }}</p>
                @foreach ($messages as $message)
                    <div class="p-3 rounded mb-2 {{ $message['sender'] === 'support' ? 'bg-light' : 'border' }}">
                        <strong>{{ ucfirst($message['sender']) }}</strong> <small>{{ $message['time'] }}</small>
                        <div style="white-space:pre-wrap">{{ $message['body'] }}</div>
                    </div>
                @endforeach
                @if (in_array($active->status,['open','in_progress'],true))
                    <form method="post" action="{{ route('cargo.support.reply', $active->id) }}">
                        @csrf
                        <input type="hidden" name="lastMessageId" value="{{ $messages->last()['id'] ?? 0 }}">
                        <label for="body">Reply to customer</label>
                        <textarea class="form-control" id="body" name="body" rows="4" maxlength="4000" required>{{ old('body') }}</textarea>
                        @error('body')<div class="text-danger">{{ $message }}</div>@enderror
                        <button type="submit" class="btn btn-primary mt-3">Send reply</button>
                    </form>
                @endif
            </div>
        </section>
        @endif
    </div>
</div>
@endsection
