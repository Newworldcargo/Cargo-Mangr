<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Crypt, DB};
use Illuminate\Support\Str;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Services\ShipmentDispatchService;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\ImpersonationService;

final class Conversation
{
    private const STATES = ['assigned', 'collected', 'handover', 'in_transit', 'awaiting_customer',
        'delivered', 'released', 'returned'];

    public static function rules(bool $staff = false): array
    {
        return [
            'requestId' => 'required|uuid',
            'action' => $staff ? 'required|in:message,claim,resolve' : 'required|in:message,escalate',
            'body' => ['required_unless:action,claim', 'nullable', 'string', 'max:500',
                'not_regex:/[\x00-\x09\x0B-\x1F\x7F]/'],
            'reviewId' => $staff ? 'required_if:action,claim,resolve|integer|min:1' : 'prohibited',
        ];
    }

    private function scope()
    {
        abort_unless(StagingDeviceGrant::enabled(), 404);
        return DB::table('mobile_assignments as a')
            ->join('shipments as s', 's.id', '=', 'a.shipment_id')
            ->join('clients as c', 'c.id', '=', 'a.client_id')
            ->whereColumn('s.branch_id', 'a.branch_id')->whereColumn('s.client_id', 'a.client_id')
            ->whereColumn('c.user_id', 'a.customer_id')->where('c.is_archived', 0)
            ->whereIn('a.state', self::STATES)->select('a.*', 's.revision as current_revision', 's.captain_id');
    }

    public function threads(int $shipment)
    {
        return $this->scope()->where('a.shipment_id', $shipment)->orderByDesc('a.id')->pluck('a.id');
    }

    public function participant(string $role, int $user, $access, ?int $assignment, array $input): array
    {
        $scope = $this->scope();
        if ($role === 'customer') {
            abort_unless($access, 403);
            $scope->where('a.customer_id', $user)->where('a.client_id', $access->id);
        } else {
            abort_unless(in_array($role, ['agent','driver'], true) && $access->app === $role
                && $access->user_id == $user, 403);
            $scope->where("a.{$role}_grant", $access->id)->where('a.branch_id', $access->branch_id);
        }
        if (!$assignment) {
            $jobs = $scope->addSelect(['last_message' => DB::table('mobile_messages as m')
                ->select('m.id')->whereColumn('m.assignment_id', 'a.id')->latest('m.id')->limit(1)])
                ->when(isset($input['before']), fn ($q) => $q->where('a.id', '<', $input['before']))
                ->orderByDesc('a.id')->limit(26)->get();
            return ['items' => $jobs->take(25)->map(fn ($job) => $this->summary($job) + [
                'lastMessageId' => (int) $job->last_message,
            ])->values(),
                'hasMore' => $jobs->count() > 25];
        }
        $job = $scope->where('a.id', $assignment)->when(isset($input['action']), fn ($q) => $q->lockForUpdate())->first();
        abort_unless($job, 404);
        return isset($input['action']) ? $this->write($job, $role, $user, $input)
            : $this->history($job, $input['after'] ?? 0);
    }

    public function staff(User $user, int $shipment, int $assignment, array $input): array
    {
        $job = $this->scope()->where('a.shipment_id', $shipment)->where('a.id', $assignment)
            ->when(isset($input['action']), fn ($q) => $q->lockForUpdate())->first();
        abort_unless($job, 404);
        abort_unless(!app(ImpersonationService::class)->isActive()
            && app(ShipmentDispatchService::class)->canManage($user, Shipment::findOrFail($shipment)), 403);
        if (!isset($input['action'])) return $this->history($job, $input['after'] ?? 0, $user->id);
        abort_if($user->id == $job->customer_id || DB::table('mobile_access_events')
            ->whereIn('id', [$job->agent_grant, $job->driver_grant])->where('user_id', $user->id)->exists(), 403);
        return $this->write($job, 'dispatch', $user->id, $input);
    }

    private function summary(object $job): array
    {
        return ['assignmentId' => (int) $job->id, 'shipmentId' => (int) $job->shipment_id,
            'state' => $job->state, 'canSend' => $job->active_shipment !== null
                && $job->shipment_revision == $job->current_revision && $job->driver_id == $job->captain_id];
    }

    private function message(object $row): array
    {
        try {
            $text = $row->body === null ? null : Crypt::decryptString($row->body);
        } catch (\Illuminate\Contracts\Encryption\DecryptException $error) {
            // Keep the remaining conversation and the dispatch controls usable.
            $text = null;
        }
        return ['id' => (int) $row->id, 'receipt' => $row->receipt, 'actor' => $row->actor,
            'action' => $row->action, 'body' => $text, 'unavailable' => $text === null && $row->body !== null,
            'occurredAt' => Carbon::parse($row->created_at)->utc()->toIso8601String()];
    }

    private function history(object $job, int $after, ?int $staff = null): array
    {
        $rows = DB::table('mobile_messages')->where('assignment_id', $job->id)
            ->where('id', '>', $after)->orderBy('id')->limit(51)->get();
        $messages = $rows->take(50)->map(fn ($row) => $this->message($row));
        $review = DB::table('mobile_support_reviews')->where('assignment_id', $job->id)->latest('id')->first();
        $support = null;
        if ($review) {
            $due = Carbon::parse($review->review_by);
            $support = ['id' => (int) $review->id, 'status' => $review->closing_message ? 'resolved'
                : ($review->owner_id ? 'claimed' : 'open'), 'reviewBy' => $due->copy()->utc()->toIso8601String(),
                'overdue' => !$review->closing_message && $due->lte(now()),
                'closureReceipt' => $review->closing_message
                    ? DB::table('mobile_messages')->where('id', $review->closing_message)->value('receipt') : null];
            if ($staff) $support['mine'] = $review->owner_id == $staff;
        }
        return $this->summary($job) + ['messages' => $messages, 'nextAfter' => $messages->last()['id'] ?? $after,
            'hasMore' => $rows->count() > 50, 'support' => $support];
    }

    private function write(object $job, string $role, int $user, array $input): array
    {
        abort_unless(DB::transactionLevel() > 0, 500);
        $action = $input['action'];
        abort_if($action === 'claim' && !empty($input['body']), 422, 'Claim support before composing a reply.');
        $key = ['assignment_id' => $job->id, 'actor' => $role, 'user_id' => $user,
            'request_id' => strtolower($input['requestId'])];
        $body = $action === 'claim' ? null : trim($input['body']);
        if ($body !== null) {
            abort_if($body === '' || !preg_match('/[\pL\pN]/u', $body), 422);
            // Reject common contact, location and credential patterns before storage.
            abort_if(preg_match('~https?://|www\.|@|(?:\d[\s().+-]*){6}|\b(?:otp|pin|password)\b~iu', $body),
                422, 'Keep contact, location and payment details out of the conversation.');
        }
        $prior = DB::table('mobile_messages')->where($key)->lockForUpdate()->first();
        if ($prior) {
            $message = $this->message($prior);
            abort_unless($prior->action === $action && $message['body'] === $body
                && $prior->review_id == ($input['reviewId'] ?? null), 409);
            return $message;
        }
        $review = DB::table('mobile_support_reviews')->where('open_assignment', $job->id)->lockForUpdate()->first();
        abort_unless($this->summary($job)['canSend'] || ($role === 'dispatch' && $review && $action !== 'message'), 409);
        if ($action === 'escalate') abort_if($review, 409, 'Support is already involved.');
        if (in_array($action, ['claim','resolve'], true)) {
            abort_unless($review && $review->id == $input['reviewId'], 409);
            if ($action === 'claim') {
                abort_if($review->owner_id && ($review->owner_id == $user || now()->lt($review->review_by)), 409);
            } else {
                abort_unless($review->owner_id == $user, 403);
            }
        }
        $id = DB::table('mobile_messages')->insertGetId($key + ['receipt' => (string) Str::uuid(),
            'review_id' => $input['reviewId'] ?? null, 'action' => $action,
            'body' => $body !== null ? Crypt::encryptString($body) : null, 'created_at' => now()]);
        if ($action === 'escalate') {
            DB::table('mobile_support_reviews')->insert(['assignment_id' => $job->id, 'open_assignment' => $job->id,
                'request_message' => $id, 'review_by' => now()->addMinutes(config('mobile_operations.support_minutes')),
                'created_at' => now(), 'updated_at' => now()]);
        } elseif ($action === 'claim') {
            DB::table('mobile_support_reviews')->where('id', $review->id)->update(['owner_id' => $user, 'updated_at' => now()]);
        } elseif ($action === 'resolve') {
            DB::table('mobile_support_reviews')->where('id', $review->id)->update([
                'open_assignment' => null, 'closing_message' => $id, 'updated_at' => now()]);
        }
        return $this->message(DB::table('mobile_messages')->find($id));
    }
}
