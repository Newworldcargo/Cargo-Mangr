<?php

namespace Modules\Cargo\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Support;

class SupportThread
{
    public function messages(Support $case)
    {
        return DB::table('support_case_messages')->where('support_id', $case->id)
            ->orderBy('id')->get()->map(fn ($row) => [
                'id' => (string) $row->id,
                'sender' => $row->from_support ? 'support' : 'customer',
                'body' => $row->body,
                'time' => \Carbon\Carbon::parse($row->created_at)->toIso8601String(),
            ]);
    }

    public function append(User $user, int $id, bool $staff, string $message, int $last): Support
    {
        if ($staff) abort_unless(app(BranchAccessService::class)->isTopAdmin($user), 403);
        return DB::transaction(function () use ($id, $user, $staff, $message, $last) {
            $query = Support::whereKey($id);
            if (!$staff) $query->where('user_id', $user->id);
            $case = $query->lockForUpdate()->firstOrFail();
            abort_unless(in_array($case->status, ['open','in_progress'], true), 409, 'Request closed.');
            // A stale form or an uncertain retry must read new replies first.
            $current = DB::table('support_case_messages')->where('support_id',$id)->max('id');
            abort_if((int) $current !== $last, 409, 'Refresh the conversation before replying.');
            abort_if(trim($message) === '', 422);
            DB::table('support_case_messages')->insert([
                'support_id'=>$id, 'author_id'=>$user->id, 'from_support'=>$staff,
                'body'=>trim($message), 'created_at'=>now(),
            ]);
            $case->status = $staff ? 'in_progress' : 'open';
            $case->portal_revision = ((int) $case->portal_revision) + 1;
            $case->save();
            return $case;
        }, 3);
    }
}
