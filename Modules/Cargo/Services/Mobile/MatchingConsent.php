<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Support\Facades\Cache;

/** A device-scoped, foreground matching lease. No coordinates or customer data. */
final class MatchingConsent
{
    public const TTL = 60;

    private static function key(Operator $operator): string
    {
        return 'matching-consent:'.hash_hmac('sha256','grant:'.$operator->grant->id,config('app.key'));
    }

    public static function equipment(Operator $operator): ?array
    {
        $equipment = config('nwc_matching.fleet')[$operator->grant->id] ?? null;
        if (!is_array($equipment) || !is_string($equipment['vehicle'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$equipment['vehicle'])
            || !is_int($equipment['capacity_g'] ?? null)
            || $equipment['capacity_g'] < 1 || $equipment['capacity_g'] > 100000000) return null;
        return $equipment;
    }

    public static function enabled(Operator $operator): bool
    {
        return config('nwc_matching.mobile_checkins') === true
            && DeliveryMatching::enabled($operator->grant->branch_id) && self::equipment($operator) !== null;
    }

    public static function capability(Operator $operator): array
    {
        $available = $operator->availability();
        return ['enabled'=>self::enabled($operator),'available'=>$available['available'],'revision'=>$available['revision']];
    }

    private static function read(Operator $operator): ?array
    {
        $row = Cache::get(self::key($operator));
        return is_array($row) && ($row['until'] ?? 0) > time() ? $row : null;
    }

    /** Caller holds the operator identity lock. Start is consent, NOT an observation. */
    public static function start(Operator $operator, int $revision, bool $showArea = false): array
    {
        abort_unless(self::enabled($operator),403,'Matching check-in unavailable.');
        $available = $operator->availability();
        abort_unless($operator->deviceHash && $available['available'] && $available['revision'] === $revision,409,'Refresh availability.');
        $old = self::read($operator);
        abort_if($old && $old['revision'] === $revision && $old['device'] !== $operator->deviceHash,409,'Matching is active on another device.');
        // A fresh explicit start on the same device supersedes its old lease.
        $now = time();
        $row = ['id'=>bin2hex(random_bytes(16)),'device'=>$operator->deviceHash,'revision'=>$revision,
            'showArea'=>$showArea && $operator->grant->app === 'agent', 'startedAt'=>$now,'until'=>$now+self::TTL];
        abort_unless(Cache::put(self::key($operator),$row,self::TTL),503,'Matching consent unavailable.');
        return ['consentId'=>$row['id'],'expiresAt'=>$row['until'],'serverTime'=>$now,'revision'=>$revision];
    }

    public static function active(Operator $operator, string $device, string $id, int $revision, int $capturedAt): ?array
    {
        if (!self::enabled($operator)) return null;
        $row = self::read($operator);
        if (!$row || $row['device'] !== $device || $row['id'] !== $id || $row['revision'] !== $revision
            || $capturedAt < $row['startedAt'] || $capturedAt > time() || $capturedAt+self::TTL <= time()) return null;
        return $row;
    }

    /** Call only under identity lock, after engine success and fresh grant/revision validation. */
    public static function renew(Operator $operator, string $device, string $id, int $revision, int $capturedAt): void
    {
        $row = self::active($operator,$device,$id,$revision,$capturedAt);
        abort_unless($row,409,'Matching consent ended. Start again.');
        $row['until'] = $capturedAt+self::TTL;
        abort_unless(Cache::put(self::key($operator),$row,max(1,$row['until']-time())),503,'Matching consent unavailable.');
    }

    /** End is idempotent and scoped to the exact device and lease; never ends a newer one. */
    public static function end(Operator $operator, string $id): array
    {
        $row = self::read($operator);
        if ($row && $row['id'] === $id) {
            abort_unless($row['device'] === $operator->deviceHash,409,'Matching consent belongs to another device.');
            Cache::forget(self::key($operator));
            abort_if(self::read($operator) === $row,503,'Matching withdrawal unconfirmed.');
        }
        // An unknown or superseded lease cannot authorize that device again.
        return ['consentId'=>$id,'ended'=>true];
    }
}
