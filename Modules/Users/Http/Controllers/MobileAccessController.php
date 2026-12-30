<?php

namespace Modules\Users\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Driver;
use Modules\Users\Services\MobileAccess;

final class MobileAccessController extends Controller
{
    public function index(Request $request, MobileAccess $access)
    {
        $access->authorize($request->user());
        $target = null;
        $apps = [];
        $history = [];
        $needsDriver = false;
        $partnerBranches = [];
        if ($request->filled('identity')) {
            $input = $request->validate(['identity' => 'required|string|max:255']);
            $key = trim($input['identity']);
            $matches = ctype_digit($key) ? User::whereKey($key) :
                User::whereRaw('LOWER(email) = ?', [mb_strtolower($key)]);
            $matches = $matches->limit(2)->get();
            if ($matches->count() !== 1) {
                return redirect()->route('users.mobile-access')->withErrors(['identity' => 'Enter a unique login email or numeric user ID.']);
            }
            $target = $matches->first();
            if ($request->isMethod('post') || !ctype_digit($key)) {
                return redirect()->route('users.mobile-access', ['identity' => $target->id]);
            }
            $partnerBranches = \Modules\Cargo\Entities\Branch::where('is_archived', 0)->orderBy('name')->get(['id', 'name']);
            $needsDriver = !Driver::where('user_id', $target->id)->exists();
            foreach (['agent', 'driver'] as $app) {
                $last = $access->latest($target->id, $app);
                $apps[$app] = [
                    'version' => $last->id ?? 0,
                    'granted' => (bool) ($last->granted ?? false),
                    'active' => $access->version($target, $app) !== null,
                    'branches' => $access->branchesFor($target, $app),
                ];
            }
            $history = DB::table('mobile_access_events')->where('user_id', $target->id)->latest('id')->limit(20)->get();
        }
        return view('users::adminLte.pages.users.mobile_access', compact('target', 'apps', 'history', 'needsDriver', 'partnerBranches'));
    }

    public function store(Request $request, MobileAccess $access, int $id, string $app)
    {
        $access->decide($request->user(), $id, $app, $request->all());
        return redirect()->route('users.mobile-access', ['identity' => $id])->with('access_saved', true);
    }
}
