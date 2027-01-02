<?php

namespace Modules\Cargo\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Modules\Cargo\Services\BranchAccessService;
use Modules\Cargo\Services\SupportThread;
use Modules\Acl\Repositories\AclRepository;
use Modules\Cargo\Http\Controllers\ClientController;
use Modules\Cargo\Http\Requests\RegisterRequest;
use Auth;
use Carbon\Carbon;
use Modules\Cargo\Entities\Support;

class SupportController extends Controller
{
    private $aclRepo;

    public function __construct(AclRepository $aclRepository)
    {
        $this->aclRepo = $aclRepository;
        // check on permissions
        $this->middleware('user_role:1|0|3|4')->only('index', 'shipmentsReport' ,'create');
        $this->middleware('user_role:4')->only('ShipmentApis');
    }

    public function inbox(Request $request, SupportThread $thread, $ticket = null)
    {
        abort_unless(app(BranchAccessService::class)->isTopAdmin($request->user()), 403);
        breadcrumb([['name'=>'Customer support']]);
        $cases = Support::latest('updated_at')->orderByDesc('id')->paginate(20);
        $active = $ticket ? Support::findOrFail($ticket) : $cases->first();
        $messages = $active ? $thread->messages($active) : collect();
        return view('cargo::adminLte.pages.support.inbox', compact('cases','active','messages'));
    }

    public function reply(Request $request, SupportThread $thread, $ticket)
    {
        abort_unless(app(BranchAccessService::class)->isTopAdmin($request->user()), 403);
        $data = $request->validate(['body'=>'required|string|max:4000','lastMessageId'=>'required|integer|min:0']);
        $thread->append($request->user(), $ticket, true, $data['body'], $data['lastMessageId']);
        return redirect()->route('cargo.support.inbox', $ticket);
    }

    public function index(){
        try {

        $tickets = Support::where('user_id', auth()->user()->id)->latest()->get(); // Fetch all tickets in descending order

        $adminTheme = env('ADMIN_THEME', 'adminLte');
        return view('cargo::'.$adminTheme.'.pages.support.index', compact('tickets'));
        } catch (\Throwable $th) {
            dd($th);
        }
    }



}