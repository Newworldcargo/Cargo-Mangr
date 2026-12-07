@php
    $zraUser = auth()->user();
    $zraTopAdmin = app(\Modules\Cargo\Services\BranchAccessService::class)->isTopAdmin($zraUser);
    $zraCanView = $zraTopAdmin || ($zraUser && in_array((int) $zraUser->role, [\App\Models\User::STAFF, 2, 3], true)
        && ($zraUser->can('view-zra-documents') || $zraUser->can('manage-zra-documents'))
        && app(\Modules\Cargo\Services\BranchAccessService::class)->branchIdsFor($zraUser)->isNotEmpty());
@endphp
@if ($zraCanView)
<li class="nav-item">
    <a href="{{ route('zra.index') }}" class="nav-link {{ request()->routeIs('zra.index', 'zra.documents.*', 'zra.submissions.*', 'zra.prepare') ? 'active' : '' }}">
        <i class="fas fa-file-invoice fa-fw" aria-hidden="true"></i><p>Fiscal status</p>
    </a>
</li>
@endif
@if ($zraTopAdmin)
<li class="nav-item">
    <a href="{{ route('zra.setup') }}" class="nav-link {{ request()->routeIs('zra.setup', 'zra.devices.*') ? 'active' : '' }}">
        <i class="fas fa-receipt fa-fw" aria-hidden="true"></i><p>ZRA setup</p>
    </a>
</li>
@endif
