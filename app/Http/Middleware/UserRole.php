<?php

namespace App\Http\Middleware;

use Closure;
use Auth;

class UserRole
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next, $roles)
    {
        $roles = explode('|', $roles);
        if (auth()->check() && (  in_array(auth()->user()->role, $roles) )) {
            abort_if(\Modules\Users\Services\ShipmentTeam::suspendedDriver(auth()->user()), 403);
            return $next($request);
        }
        else{
            abort(404);
        }
    }
}
