<?php

namespace App\Http\Controllers;

use App\Models\Consignment;
use App\Services\PendingParcelContact;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Cargo\Entities\Shipment;

class PendingParcelContactController extends Controller
{
    public function index(Request $request, Consignment $consignment, PendingParcelContact $contacts)
    {
        $branches = $contacts->accessibleBranches($request->user(), $consignment);
        $pending = $contacts->viewablePendingParcels($request->user(), $consignment, $branches);
        abort_if($branches->isEmpty() && ! (clone $pending)->exists(), 403);
        $tracking = $request->validate(['tracking' => 'nullable|string|max:190'])['tracking'] ?? '';
        $parcels = $pending
            ->when($tracking !== '', fn ($query) => $query->where('code', strtoupper(trim($tracking))))
            ->latest('id')->paginate(30)->withQueryString();

        return view('cargo::adminLte.pages.consignments.pending-parcels', compact('consignment', 'branches', 'parcels', 'tracking'));
    }

    public function store(Request $request, Consignment $consignment, PendingParcelContact $contacts)
    {
        $branches = $contacts->accessibleBranches($request->user(), $consignment);
        abort_if($branches->isEmpty(), 403);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', Rule::in($branches->modelKeys())],
            'code' => ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9]+(?:[-\/]?[A-Za-z0-9]+)*$/D'],
            'mark' => 'nullable|string|max:190',
            'registration_name' => 'nullable|string|max:190',
            'description' => 'nullable|string|max:1000',
            'pieces' => 'required|integer|min:1|max:9999',
            'weight' => 'nullable|numeric|min:0|max:999999',
        ]);
        $shipment = $contacts->register($consignment, $data + [
            'name' => $data['registration_name'] ?? null,
            'shipping_date' => Carbon::parse($consignment->cargo_date ?: now())->toDateString(),
        ]);

        return redirect()->route('consignments.pending-parcels', [$consignment, 'tracking' => $shipment->code])
            ->with('success', "{$shipment->code} is registered and ready to sync to WMS for check-in.");
    }

    public function contact(Request $request, Consignment $consignment, Shipment $shipment, PendingParcelContact $contacts)
    {
        $branches = $contacts->accessibleBranches($request->user(), $consignment);
        abort_unless($contacts->viewablePendingParcels($request->user(), $consignment, $branches)
            ->whereKey($shipment->id)->exists(), 404);
        $data = $request->validate([
            'name' => 'required|string|max:190',
            'phone' => 'required|string|max:40',
            'email' => 'nullable|email|max:190',
        ]);
        $contacts->attach($shipment, $data, $request->user());

        return redirect()->route('consignments.pending-parcels', $consignment)
            ->with('success', "Contact linked to {$shipment->code}. Continue using the same barcode.");
    }

}
