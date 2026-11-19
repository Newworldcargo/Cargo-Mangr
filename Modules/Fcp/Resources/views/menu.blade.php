@if(app(\Modules\Fcp\Services\FcpLedger::class)->allowed(auth()->user()))
<li class="nav-item"><a href="{{ route('fcp.index') }}" class="nav-link {{ request()->routeIs('fcp.*') ? 'active' : '' }}"><i class="nav-icon fas fa-exchange-alt" aria-hidden="true"></i><p>FCP Payments</p></a></li>
@endif
