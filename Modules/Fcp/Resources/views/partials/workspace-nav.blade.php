<nav class="fcp-workspace-nav" aria-label="Supplier payments">
    <a href="{{ route('fcp.index') }}" @if ($active === 'transactions') aria-current="page" @endif>
        <i class="fas fa-exchange-alt" aria-hidden="true"></i> Transactions
    </a>
    <a href="{{ route('fcp.customer-requests') }}" @if ($active === 'requests') aria-current="page" @endif>
        <i class="fas fa-inbox" aria-hidden="true"></i> Customer requests
    </a>
</nav>
