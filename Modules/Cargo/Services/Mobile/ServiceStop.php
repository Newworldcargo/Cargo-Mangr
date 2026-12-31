<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Users\Services\MobileAccess;

/** A short-lived selection for location prompts only. It never advances custody. */
final class ServiceStop
{
    public function __construct(private Workboard $board)
    {
    }

    private static function state(string $role): string
    {
        return $role === 'agent' ? 'assigned' : 'in_transit';
    }

    private function selected(Operator $operator): ?object
    {
        $stop = DB::table('mobile_service_stops')->where('user_id', $operator->user->id)
            ->where('expires_at', '>', now())->first();
        if (!$stop) return null;
        // Operator::session/current already resolved the active grant on this request.
        $owner = $operator;
        if ($stop->role !== $operator->grant->app) {
            if (app(MobileAccess::class)->version($operator->user, $stop->role) != $stop->grant_id) return null;
            $owner = Operator::current($operator->user->id, $stop->role);
        }
        if ($owner->grant->id != $stop->grant_id) return null;
        $device = DB::table('staging_mobile_grants')->where('device_hash', $stop->device_hash)
            ->where('user_id', $stop->user_id)->where('role', $stop->role)->where('access_version', $stop->grant_id)
            ->where('password_binding', hash('sha256', $operator->user->password))->exists();
        if (!$device || !$this->board->active($owner)->where('a.id', $stop->assignment_id)
            ->where('a.state', self::state($stop->role))->where('a.revision', $stop->revision)
            ->where('a.position', $stop->position)->exists()) return null;

        return $stop;
    }

    public function forJob(Operator $operator, object $job): object
    {
        $stop = $this->selected($operator);
        abort_unless($stop && $stop->assignment_id == $job->id && $stop->revision == $job->revision
            && $stop->grant_id == $operator->grant->id, 404);
        return $stop;
    }

    public function status(Operator $operator): array
    {
        $stop = $this->selected($operator);
        if (!$stop) return ['currentStop' => null, 'busy' => false];
        if ($stop->device_hash !== $operator->deviceHash) return ['currentStop' => null, 'busy' => true];

        return ['busy' => false, 'currentStop' => [
            'sessionId' => $stop->session_id, 'assignmentId' => (int) $stop->assignment_id,
            'revision' => (int) $stop->revision, 'kind' => $stop->role === 'agent' ? 'collection' : 'delivery',
            'expiresAt' => Carbon::parse($stop->expires_at)->timestamp,
        ]];
    }

    /** Caller holds the user lock through Operator::session in a transaction. */
    public function start(Operator $operator, int $assignment, int $revision): array
    {
        $role = $operator->grant->app;
        $job = $this->board->active($operator)->where('a.id', $assignment)->lockForUpdate()->firstOrFail();
        abort_unless(!$job->incident_status && $job->state === self::state($role) && $job->version == $revision, 409);
        $current = $this->status($operator);
        abort_if($current['busy'], 409, 'Finish the existing stop on the original device.');
        if ($current['currentStop']) {
            abort_unless($current['currentStop']['assignmentId'] === $assignment, 409, 'End the current stop first.');
            return $current;
        }
        // A custody transition invalidates the previous revision without making
        // collection or presentation depend on the location subsystem.
        DB::table('mobile_service_stops')->where('assignment_id', $assignment)
            ->where('revision', '!=', $revision)->delete();
        DB::table('mobile_service_stops')->updateOrInsert(['user_id' => $operator->user->id], [
            'session_id' => (string) Str::uuid(), 'assignment_id' => $assignment, 'revision' => $revision,
            'role' => $role, 'grant_id' => $operator->grant->id, 'position' => $job->position,
            'device_hash' => $operator->deviceHash, 'expires_at' => now()->addMinutes(30),
        ]);
        return $this->status($operator);
    }

    public function end(Operator $operator, string $session): array
    {
        DB::table('mobile_service_stops')->where('user_id', $operator->user->id)
            ->where('device_hash', $operator->deviceHash)->where('session_id', $session)->delete();
        return $this->status($operator);
    }
}
