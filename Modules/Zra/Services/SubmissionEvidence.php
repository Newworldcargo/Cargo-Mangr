<?php

namespace Modules\Zra\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** One durable row per operation. Raw exchange data is encrypted and never sent to views. */
final class SubmissionEvidence
{
    public static function begin(object $row, string $operation, ?int $actor = null, ?array $request = null): int
    {
        $json = $request === null ? null : json_encode($request, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        return DB::table('zra_submission_evidence')->insertGetId([
            'submission_id'=>$row->id, 'actor_id'=>$actor, 'attempt'=>$row->attempts,
            'operation'=>$operation, 'outcome'=>'started', 'started_at'=>now(),
            'request_hash'=>$json === null ? null : hash('sha256', $json),
            'request'=>$json === null ? null : Crypt::encryptString($json),
        ]);
    }

    public static function response(int $id, int $status, string $body): void
    {
        $decoded = json_decode($body, true);
        $code = is_array($decoded) ? ($decoded['resultCd'] ?? null) : null;
        DB::table('zra_submission_evidence')->where('id', $id)->update([
            'http_status'=>$status, 'response'=>Crypt::encryptString($body),
            'result_code'=>is_string($code) && preg_match('/^[A-Za-z0-9_-]{1,20}$/D', $code) ? $code : null,
        ]);
    }

    public static function finish(int $id, string $outcome, string $message): void
    {
        DB::table('zra_submission_evidence')->where('id', $id)->whereNull('finished_at')->update([
            'outcome'=>$outcome, 'message'=>$message, 'finished_at'=>now(),
        ]);
    }

    public static function note(object $row, string $operation, string $outcome, string $message, ?int $actor = null): void
    {
        self::finish(self::begin($row, $operation, $actor), $outcome, $message);
    }
}
