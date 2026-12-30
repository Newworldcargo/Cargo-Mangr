<?php

namespace Modules\Users\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class MobileApplications
{
    public const PENDING = ['submitted', 'under_review'];

    public static function find(int $user, string $app): ?object
    {
        return DB::table('mobile_applications')->where(['user_id' => $user, 'app' => $app])->first();
    }

    public static function details(object $row): array
    {
        return json_decode(Crypt::decryptString($row->payload), true, 16, JSON_THROW_ON_ERROR);
    }

    // All transitions run under the same user row lock as manual access decisions.
    private static function record(object $row, int $actor, string $status, ?string $reason = null): void
    {
        $row->status = $status;
        $row->feedback = $reason;
        $row->updated_at = now();
        ++$row->version;
        if (isset($row->id)) {
            DB::table('mobile_applications')->where('id', $row->id)->update((array) $row);
        } else {
            $row->created_at = now();
            $row->id = DB::table('mobile_applications')->insertGetId((array) $row);
        }
        DB::table('mobile_application_events')->insert([
            'application_id' => $row->id, 'actor_id' => $actor, 'version' => $row->version,
            'status' => $status, 'reason' => $reason, 'created_at' => now(),
        ]);
    }

    public static function granted(int $user, string $app, int $actor, bool $reviewed): void
    {
        $row = self::find($user, $app);
        if ($row && !in_array($row->status, ['approved', 'provisioned'], true)) {
            self::record($row, $actor, $reviewed ? 'approved' : 'provisioned');
        }
    }

    public function update(User $user, string $app, array $input): object
    {
        $data = validator($input, [
            'version' => 'required|integer|min:0',
            'action' => 'required|in:save,submit,withdraw',
        ])->validate();
        $row = self::find($user->id, $app) ?? (object) [
            'user_id' => $user->id, 'app' => $app, 'version' => 0, 'status' => 'new',
        ];
        abort_if((int) $row->version !== (int) $data['version'], 409);
        if ($data['action'] === 'withdraw') {
            abort_unless(in_array($row->status, self::PENDING, true), 409);
            self::record($row, $user->id, 'withdrawn');
            return $row;
        }
        abort_if(in_array($row->status, self::PENDING, true), 409);
        $kind = validator($input, ['kind' => $app === 'driver' ? 'required|in:driver' : 'required|in:staff,partner'])
            ->validate()['kind'];
        $fields = match ($kind) {
            'driver' => ['national_id' => 'max:100', 'country_code' => 'max:8',
                'responsible_mobile' => 'min:5|max:30', 'responsible_name' => 'max:100'],
            'staff' => ['staff_reference' => 'max:100'],
            'partner' => ['organization' => 'max:120', 'partner_reference' => 'max:100'],
        };
        $submit = $data['action'] === 'submit';
        $rules = ['details' => 'present|array:'.implode(',', array_keys($fields))];
        foreach ($fields as $key => $rule) {
            $rules['details.'.$key] = ($submit ? 'required' : 'nullable').'|string|'.$rule;
        }
        $details = validator($input, $rules)->validate()['details'];
        $row->kind = $kind;
        $row->payload = Crypt::encryptString(json_encode($details, JSON_THROW_ON_ERROR));
        self::record($row, $user->id, $submit ? 'submitted' : 'draft');
        return $row;
    }

    public function review(User $actor, int $id, array $input, MobileAccess $access): void
    {
        $access->authorize($actor);
        $data = validator($input, [
            'version' => 'required|integer|min:1', 'reason' => 'required|string|max:255',
            'decision' => 'required|in:under_review,changes_requested,rejected,approved',
            'confirm_link' => 'required_if:decision,approved|nullable|in:1',
            'branch_id' => 'required_if:decision,approved|nullable|integer|min:1',
            'access_version' => 'required_if:decision,approved|nullable|integer|min:0',
        ])->validate();
        $target = DB::table('mobile_applications')->where('id', $id)->value('user_id');
        abort_unless($target, 404);
        abort_if((int) $target === (int) $actor->id, 403);
        DB::transaction(function () use ($id, $target, $actor, $data, $access) {
            User::lockForUpdate()->findOrFail($target);
            $row = DB::table('mobile_applications')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && in_array($row->status, self::PENDING, true)
                && (int) $row->version === (int) $data['version'] && $row->status !== $data['decision'], 409);
            if ($data['decision'] !== 'approved') {
                self::record($row, $actor->id, $data['decision'], $data['reason']);
                return;
            }
            $details = self::details($row);
            $access->decide($actor, $target, $row->app, [
                'version' => $data['access_version'], 'action' => 'grant', 'reason' => $data['reason'],
                'branch_id' => $data['branch_id'], 'confirm_link' => 1,
                'partner_organization' => $row->kind === 'partner' ? $details['organization'] : null,
            ] + $details, true);
        }, 3);
    }
}
