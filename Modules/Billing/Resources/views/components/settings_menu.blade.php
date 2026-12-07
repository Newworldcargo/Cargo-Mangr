@if (app(\Modules\Cargo\Services\BranchAccessService::class)->isTopAdmin(auth()->user()) || auth()->user()?->can('manage-billing-settings'))
<li class="nav-item">
    <a href="{{ route('billing.settings') }}" class="nav-link {{ request()->routeIs('billing.settings*', 'billing.shipping-tariffs*') ? 'active' : '' }}">
        <i class="fas fa-file-invoice-dollar fa-fw" aria-hidden="true"></i><p>Sales settings</p>
    </a>
</li>
@endif
