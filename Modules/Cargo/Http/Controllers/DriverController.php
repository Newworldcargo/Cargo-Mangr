<?php

namespace Modules\Cargo\Http\Controllers;

use Illuminate\Contracts\Support\Renderable;
use Illuminate\Http\Request;
use Modules\Cargo\Services\ProfileDeletionService;
use Illuminate\Routing\Controller;
use Modules\Cargo\Http\DataTables\DriversDataTable;
use Modules\Cargo\Http\Requests\DriverRequest;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Mission;
use App\Models\User;
use Modules\Users\Services\ShipmentTeam;
use Illuminate\Support\Facades\Storage;
use Modules\Cargo\Http\Helpers\UserRegistrationHelper;
use Modules\Users\Events\UserCreatedEvent;
use Modules\Users\Events\UserUpdatedEvent;
use Modules\Cargo\Events\AddDriver;
use Modules\Acl\Repositories\AclRepository;

class DriverController extends Controller
{
    private $aclRepo;

    public function __construct(AclRepository $aclRepository)
    {
        $this->aclRepo = $aclRepository;
        if (app()->environment('staging', 'testing')) {
            $this->middleware(function (Request $request, $next) {
                $actor = $request->user();
                $policy = app(ShipmentTeam::class);
                $method = $request->route()->getActionMethod();
                $id = $request->route('driver') ?? $request->route('id');
                if ((int) $actor->role === 5 && in_array($method, ['show','profile','update'], true)) {
                    abort_if(ShipmentTeam::suspendedDriver($actor), 403);
                    $own = Driver::where('user_id', $actor->id)->where('is_archived', 0)->findOrFail($id);
                    abort_if($request->filled('branch_id') && $request->branch_id != $own->branch_id, 403);
                    return $next($request);
                }
                $action = match ($method) {
                    'create','store' => 'create', 'edit','update' => 'edit',
                    'destroy','multiDestroy' => 'delete', default => 'view',
                };
                abort_unless($policy->allows($actor, 'driver', $action), 403);
                if ($method === 'store' && is_string($request->email) && filter_var(trim($request->email), FILTER_VALIDATE_EMAIL)) {
                    $existing = ShipmentTeam::lookup($request->email);
                    if ($existing) {
                        return redirect()->route('shipment.team', 'link-driver')->with('driver_lookup', $existing->id);
                    }
                }
                if (in_array($method, ['show','edit','update','destroy','multiDestroy'], true)) {
                    $ids = $method === 'multiDestroy' ? $request->validate(['ids'=>'required|array','ids.*'=>'integer|distinct'])['ids'] : [$id];
                    $drivers = Driver::whereKey($ids)->get();
                    abort_unless($drivers->count() === count($ids), 404);
                    foreach ($drivers as $driver) {
                        $policy->check($actor, 'driver', $action, $driver->branch_id, User::find($driver->user_id));
                        if ($action === 'edit' && $request->filled('branch_id')) {
                            $policy->check($actor, 'driver', 'edit', (int) $request->branch_id);
                            abort_if($driver->branch_id != $request->branch_id && app(\Modules\Users\Services\MobileAccess::class)
                                ->latest($driver->user_id, 'driver'), 409, 'Review the linked mobile membership first.');
                        }
                    }
                }
                return $next($request);
            })->except('ajaxGetDrivers');
        }
        // check on permissions
        $this->middleware('user_role:1|0|3')->only('index','driversReport');
        $this->middleware('user_role:1|0|3|5')->only('show');
        $this->middleware('user_role:1|0|3')->only('create', 'store');
        $this->middleware('user_role:1|0|3')->only('edit');
        $this->middleware('user_role:1|0|3|5')->only('update');
        $this->middleware('user_role:1|0|3')->only('destroy', 'multiDestroy');
        $this->middleware('user_role:5')->only('profile');
    }

    /**
     * Display a listing of the resource.
     * @return Renderable
     */
    public function index(DriversDataTable $dataTable)
    {
        breadcrumb([
            [
                'name' => __('cargo::view.dashboard'),
                'path' => fr_route('admin.dashboard')
            ],
            [
                'name' => __('cargo::view.drivers')
            ]
        ]);
        $data_with = [];
        $share_data = array_merge(get_class_vars(DriversDataTable::class), $data_with);
        $adminTheme = env('ADMIN_THEME', 'adminLte');
        return $dataTable->render('cargo::'.$adminTheme.'.pages.drivers.index', $share_data);
    }

    /**
     * Show the form for creating a new resource.
     * @return Renderable
     */
    public function create()
    {
        breadcrumb([
            [
                'name' => __('cargo::view.dashboard'),
                'path' => fr_route('admin.dashboard')
            ],
            [
                'name' => __('cargo::view.drivers'),
                'path' => fr_route('drivers.index')
            ],
            [
                'name' => __('cargo::view.add_driver'),
            ],
        ]);
        if (app()->environment('staging', 'testing') && (int) auth()->user()->role !== 5) {
            $branches = app(ShipmentTeam::class)->branches(auth()->user());
        } elseif(auth()->user()->role == 3){
            $branches = Branch::where('is_archived',0)->where('user_id',auth()->user()->id)->get();
        }else{
            $branches = Branch::where('is_archived',0)->get();
        }
        $adminTheme = env('ADMIN_THEME', 'adminLte');return view('cargo::'.$adminTheme.'.pages.drivers.create')->with(['branches' => $branches]);
    }

    /**
     * Store a newly created resource in storage.
     * @param Request $request
     * @return Renderable
     */
    public function store(DriverRequest $request)
    {
        if (app()->environment('staging', 'testing')) {
            app(ShipmentTeam::class)->submit($request, 'driver', null);
            return redirect()->route('shipment.team', 'link-driver')->with('team_message', 'Driver pending independent approval.');
        }

        $data = $request->only(['name', 'email', 'password', 'country_code' , 'responsible_mobile','responsible_name','national_id','branch_id']);

        $Userdata['name']     = $data['name'];
        $Userdata['email']    = $data['email'];
        $Userdata['password'] = $data['password'];
        $Userdata['role']     = 5;
        $userRegistrationHelper = new UserRegistrationHelper();
		$response = $userRegistrationHelper->NewUser($Userdata);
        if(!$response['success']){
            throw new \Exception($response['error_msg']);
        }

        $data['code']    = 0;
        $data['user_id'] = $response['user']['id'];
        $data['created_by'] = auth()->check() ? auth()->id() : null;
        unset($data['password']);

        $model = new Driver();
        $model->fill($data);
        if (!$model->save()){
            throw new \Exception();
        }
        $model->code = $model->id;
        if (!$model->save()){
            throw new \Exception();
        }
        // $model->addFromMediaLibraryRequest($request->image)->toMediaCollection('avatar');
        if ($request->hasFile('image')) {
            // Delete old avatar if exists
            if ($model->avatar) {
                Storage::disk('public')->delete($model->avatar);
            }

            // Store new avatar
            $imagePath = $request->file('image')->store('avatars', 'public');
            $model->avatar = $imagePath;
            $model->save();
        }
        event(new AddDriver($model));
        return redirect()->route('drivers.index')->with(['message_alert' => __('cargo::messages.created')]);

    }

    /**
     * Show the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function show($id)
    {
        breadcrumb([
            [
                'name' => __('cargo::view.dashboard'),
                'path' => fr_route('admin.dashboard')
            ],
            [
                'name' => __('view.profile_details')
            ],
        ]);
        $user = Driver::findOrFail($id);
        $items = Mission::where('captain_id', $id)->count();
        $adminTheme = env('ADMIN_THEME', 'adminLte');return view('cargo::'.$adminTheme.'.pages.drivers.show')->with(['model' => $user, 'items' => $items]);
    }

    /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function edit($id)
    {
        breadcrumb([
            [
                'name' => __('cargo::view.dashboard'),
                'path' => fr_route('admin.dashboard')
            ],
            [
                'name' => __('cargo::view.drivers'),
                'path' => fr_route('drivers.index')
            ],
            [
                'name' => __('cargo::view.edit_driver'),
            ],
        ]);
        $driver = Driver::findOrFail($id);
        if (app()->environment('staging', 'testing') && (int) auth()->user()->role !== 5) {
            $branches = app(ShipmentTeam::class)->branches(auth()->user());
        } elseif(auth()->user()->role == 3){
            $branches = Branch::where('is_archived',0)->where('user_id',auth()->user()->id)->get();
        }else{
            $branches = Branch::where('is_archived',0)->get();
        }
        $adminTheme = env('ADMIN_THEME', 'adminLte');return view('cargo::'.$adminTheme.'.pages.drivers.edit')->with(['model' => $driver, 'branches' => $branches]);
    }


        /**
     * Show the form for editing the specified resource.
     * @param int $id
     * @return Renderable
     */
    public function profile($id)
    {
        breadcrumb([
            [
                'name' => __('cargo::view.dashboard'),
                'path' => fr_route('admin.dashboard')
            ],
            [
                'name' => __('cargo::view.edit_profile'),
            ],
        ]);

        $driver = Driver::findOrFail($id);
        if(auth()->user()->role == 3){
            $branches = Branch::where('is_archived',0)->where('user_id',auth()->user()->id)->get();
        }else{
            $branches = Branch::where('is_archived',0)->get();
        }
        $adminTheme = env('ADMIN_THEME', 'adminLte');return view('cargo::'.$adminTheme.'.pages.drivers.edit-profile')->with(['model' => $driver, 'branches' => $branches]);
    }


    /**
     * Update the specified resource in storage.
     * @param Request $request
     * @param int $id
     * @return Renderable
     */
    public function update(DriverRequest $request, $id)
    {
        if (env('DEMO_MODE') == 'On') {
            return redirect()->back()->with(['error_message_alert' => __('view.demo_mode')]);
        }

        $driver = Driver::findOrFail($id);

        $data = $request->only(['name', 'email', 'password', 'responsible_mobile' , 'country_code' , 'responsible_name','national_id','branch_id']);

        $Userdata['name']     = $data['name'];
        $Userdata['email']    = $data['email'];
        $Userdata['password'] = $data['password'] ?? null;
        $response = UserRegistrationHelper::updateProfile($driver, $Userdata);
        if(!$response['success']){
            throw new \Exception($response['error_msg']);
        }

        $data['updated_by'] = auth()->check() ? auth()->id() : null;
        unset($data['password']);

        $driver->fill($data);
        if (!$driver->save()){
            throw new \Exception();
        }
        $driver->syncFromMediaLibraryRequest($request->image)->toMediaCollection('avatar');
        return redirect()->back()->with(['message_alert' => __('cargo::messages.saved')]);
    }

    /**
     * Remove the specified resource from storage.
     * @param int $id
     * @return Renderable
     */
    public function destroy($id)
    {
        if (env('DEMO_MODE') == 'On') {
            return redirect()->back()->with(['error_message_alert' => __('view.demo_mode')]);
        }

        app(ProfileDeletionService::class)->delete(Driver::class, [$id]);
        return response()->json(['message' => __('cargo::messages.deleted')]);
    }


    /**
     * Remove multi user from database.
     * @param Request $request
     * @return Renderable
     */
    public function multiDestroy(Request $request)
    {
        if (env('DEMO_MODE') == 'On') {
            return redirect()->back()->with(['error_message_alert' => __('view.demo_mode')]);
        }

        app(ProfileDeletionService::class)->delete(Driver::class, $request->input('ids', []));
        return response()->json(['message' => __('cargo::messages.multi_deleted')]);
    }

    public function ajaxGetDrivers(Request $request){
        if(isset($request->branch_id)){
            if (app()->environment('staging', 'testing')) {
                abort_unless(app(\Modules\Cargo\Services\BranchAccessService::class)
                    ->shipmentBranchIdsFor($request->user())->contains((int) $request->branch_id), 403);
            }
            $drivers = Driver::where('is_archived',0)->where('branch_id', $request->branch_id)->get();
            return response()->json($drivers);
        }
    }

    public function driversReport(DriversDataTable $dataTable)
    {
        breadcrumb([
            [
                'name' => __('cargo::view.dashboard'),
                'path' => fr_route('admin.dashboard')
            ],
            [
                'name' => __('cargo::view.drivers_report')
            ]
        ]);
        $data_with = [];
        $share_data = array_merge(get_class_vars(DriversDataTable::class), $data_with);
        $adminTheme = env('ADMIN_THEME', 'adminLte');
        return $dataTable->render('cargo::'.$adminTheme.'.pages.drivers.report', $share_data);
    }
}