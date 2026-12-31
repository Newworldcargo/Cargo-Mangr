@php($review = $chat['support'])
@php($pending = $review && $review['status'] !== 'resolved')
@php($threadUrl = ['mobile' => $item->id, 'thread' => $chat['assignmentId']])
<details class="card mb-3" @if($pending || request()->has('thread')) open @endif>
    <summary class="p-4 font-weight-bold">
        Delivery messages · #{{ $chat['assignmentId'] }}
        @if($pending)
            <span class="badge badge-warning">{{ $review['overdue'] ? 'Overdue' : 'Support requested' }}</span>
        @endif
    </summary>
    <div class="card-body pt-0 px-4">
        @if($threads->count() > 1)
            <nav class="mb-3" aria-label="Assignment conversations">
                @foreach($threads as $threadId)
                    <a class="btn btn-sm {{ $threadId == $chat['assignmentId'] ? 'btn-primary' : 'btn-light' }}"
                       href="{{ route('shipments.dispatch.index', ['mobile'=>$item->id, 'thread'=>$threadId]) }}">#{{ $threadId }}</a>
                @endforeach
            </nav>
        @endif
        <p class="text-muted">Shared with the Customer, Agent, Driver and authorized dispatch staff for this assignment.</p>
        @if($review)
            @if($pending)
                <p>Support #{{ $review['id'] }} · {{ $review['mine'] ? 'Assigned to you' : ucfirst($review['status']) }}
                    · Review by {{ \Illuminate\Support\Carbon::parse($review['reviewBy'])->format('d M Y H:i') }} UTC</p>
            @else
                <p>Support resolved · Receipt {{ $review['closureReceipt'] }}</p>
            @endif
        @endif
        <div class="mb-3 overflow-auto" style="max-height:22rem">
            @forelse($chat['messages'] as $entry)
                <div class="border-bottom py-2 text-break">
                    <strong>{{ ucfirst($entry['actor']) }}</strong>
                    <span class="text-muted ml-2">{{ ucfirst($entry['action']) }} · {{ \Illuminate\Support\Carbon::parse($entry['occurredAt'])->format('d M H:i') }} UTC</span>
                    @if($entry['unavailable'])<div>Message unavailable</div>@endif
                    @if($entry['body'])<div>{{ $entry['body'] }}</div>@endif
                </div>
            @empty
                <p class="text-muted">No messages on this page.</p>
            @endforelse
        </div>
        @if(request('after'))<a class="mr-3" href="{{ route('shipments.dispatch.index',$threadUrl) }}">First messages</a>@endif
        @if($chat['hasMore'])<a href="{{ route('shipments.dispatch.index',$threadUrl + ['after'=>$chat['nextAfter']]) }}">Newer messages</a>@endif
        @if($chat['canSend'] || $pending)
            <form method="POST" class="mt-3" action="{{ route('shipments.dispatch.store', $item->id) }}">
                @csrf
                <input type="hidden" name="mobile_action" value="conversation">
                <input type="hidden" name="assignment" value="{{ $chat['assignmentId'] }}">
                <input type="hidden" name="requestId" value="{{ \Illuminate\Support\Str::uuid() }}">
                @if($pending)<input type="hidden" name="reviewId" value="{{ $review['id'] }}">@endif
                @if($chat['canSend'] || ($pending && $review['mine']))
                    <label class="d-block">Shared message
                        <textarea class="form-control" rows="2" name="body" maxlength="500" required placeholder="Leave out contact details, addresses and payment information"></textarea>
                    </label>
                @endif
                @if($chat['canSend'])<button class="btn btn-primary" name="action" value="message">Send message</button>@endif
                @if($pending && $review['mine'])
                    <button class="btn btn-light-primary" name="action" value="resolve">Send resolution and close support</button>
                @elseif($pending && ($review['status'] === 'open' || $review['overdue']))
                    <button class="btn btn-light-primary" formnovalidate name="action" value="claim">{{ $review['overdue'] ? 'Take overdue request' : 'Claim request' }}</button>
                @endif
            </form>
        @else
            <small>Assignment closed · Read only</small>
        @endif
    </div>
</details>
