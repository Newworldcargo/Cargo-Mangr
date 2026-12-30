<?php

namespace Modules\Users\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Branch;
use Modules\Users\Services\MobileAccess;
use Modules\Users\Services\MobileApplications;

final class MobileApplicationController extends Controller
{
    public function index(Request $request, MobileAccess $access)
    {
        $access->authorize($request->user());
        $rows = DB::table('mobile_applications as a')->join('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('a.status', MobileApplications::PENDING)->orderBy('a.updated_at')
            ->paginate(10, ['a.*', 'u.name', 'u.email']);
        foreach ($rows as $row) {
            $row->documents = MobileApplications::documents($row->id);
            $row->details = MobileApplications::details($row);
            $row->accessVersion = $access->latest($row->user_id, $row->app)->id ?? 0;
        }
        $branches = Branch::where('is_archived', 0)->orderBy('name')->get(['name', 'id']);
        return response()->view('users::adminLte.pages.users.applications', compact('rows', 'branches'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, int $id, string $kind, MobileAccess $access)
    {
        $access->authorize($request->user());
        $document = DB::table('mobile_application_documents as d')
            ->join('mobile_applications as a', 'a.id', '=', 'd.application_id')
            ->whereIn('a.status', MobileApplications::PENDING)
            ->where('a.id', $id)->where('d.kind', $kind)->first(['d.*']);
        abort_unless($document, 404);
        $extension = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$document->mime];
        return response(Crypt::decryptString($document->ciphertext), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$document->kind.'.'.$extension.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function review(Request $request, int $id, MobileApplications $applications, MobileAccess $access)
    {
        $applications->review($request->user(), $id, $request->all(), $access);
        return redirect()->route('users.applications')->with('reviewed', true);
    }
}
