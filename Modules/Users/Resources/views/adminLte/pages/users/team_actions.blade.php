<div class="text-nowrap">
    @if($admin && $member->granted)
        <a class="btn btn-sm btn-secondary btn-action-table" href="{{ route('shipment.float',['user'=>$member->id,'app'=>$app]) }}" title="Float &amp; earnings" aria-label="Float &amp; earnings"><i class="fas fa-wallet fa-fw"></i></a>
    @endif
    <a class="btn btn-sm btn-secondary btn-action-table" href="{{ $manage }}" title="View membership" aria-label="View membership"><i class="fas fa-eye fa-fw"></i></a>
</div>
