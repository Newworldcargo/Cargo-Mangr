<?php

namespace Modules\Users\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

    public function update(User $user, string $app, array $input, string $session): object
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
        $fields = ['national_id' => 'max:100', 'applicant_phone' => ApplicantPhone::RULE] + match ($kind) {
            'driver' => [
                'country_code' => 'regex:/^\+?[1-9][0-9]{0,2}$/D', 'responsible_mobile' => 'regex:/^[0-9]{5,14}$/D',
                'responsible_name' => 'max:100', 'licence_number' => 'max:64', 'licence_class' => 'max:32',
                'licence_expiry' => ['date_format:Y-m-d', 'after_or_equal:today'],
                'vehicle_registration' => 'max:32', 'vehicle_type' => 'max:64', 'fleet_reference' => 'max:100',
            ],
            'staff' => ['staff_reference' => 'max:100', 'service_area' => 'max:150'],
            'partner' => ['organization' => 'max:120', 'partner_reference' => 'max:100',
                'service_area' => 'max:150', 'business_premises' => 'max:500'],
        };
        $submit = $data['action'] === 'submit';
        $rules = ['details' => 'present|array:'.implode(',', array_keys($fields))];
        foreach ($fields as $key => $rule) {
            $presence = $submit ? 'required' : 'nullable';
            if ($submit && $kind === 'driver') {
                $presence = match ($key) {
                    'vehicle_registration' => 'required_without:details.fleet_reference|nullable',
                    'vehicle_type' => 'required_with:details.vehicle_registration|nullable',
                    'fleet_reference' => 'nullable',
                    default => $presence,
                };
            }
            $rules['details.'.$key] = array_merge(explode('|', $presence), ['string'], (array) $rule);
        }
        $details = validator($input, $rules)->validate()['details'];
        if ($submit && $kind === 'driver') {
            ApplicantPhone::validateOwner($details, 'details.');
        }
        $phone = $details['applicant_phone'] ?? null;
        $old = isset($row->id) ? self::details($row) : [];
        if (($old['applicant_phone'] ?? null) !== $phone || empty($row->phone_verified_at)) {
            $row->phone_verified_at = $phone ? ApplicantPhone::verifiedAt($session, $phone) : null;
        }
        $binding = ApplicantEmail::binding($user);
        if (!hash_equals($binding, (string) ($row->email_binding ?? ''))) {
            $row->email_binding = ApplicantEmail::verified($user, $session) ? $binding : null;
        }
        if ($submit && !$row->phone_verified_at && !$row->email_binding) {
            throw ValidationException::withMessages(['details.applicant_phone' => 'Verify by email or SMS before submitting.']);
        }
        if (isset($row->id) && $row->kind !== $kind) {
            DB::table('mobile_application_documents')->where('application_id', $row->id)->delete();
        }
        $row->kind = $kind;
        $row->payload = Crypt::encryptString(json_encode($details, JSON_THROW_ON_ERROR));
        self::record($row, $user->id, $submit ? 'submitted' : 'draft');
        return $row;
    }

    public static function documents(int $application): array
    {
        return DB::table('mobile_application_documents')->where('application_id', $application)
            ->orderBy('kind')->pluck('kind')->all();
    }

    public function document(User $user, string $app, array $input, bool $remove): object
    {
        $row = self::find($user->id, $app);
        abort_unless($row && in_array($row->status, ['draft', 'withdrawn', 'changes_requested', 'rejected'], true), 409);
        $allowed = match ($row->kind) {
            'driver' => 'identity,licence,vehicle',
            'partner' => 'identity,business,premises',
            'staff' => 'identity,employment',
        };
        $data = validator($input, [
            'version' => 'required|integer|min:1', 'kind' => 'required|in:'.$allowed,
            'file' => $remove ? 'prohibited' : 'required|file|max:1024|mimetypes:image/jpeg,image/png,application/pdf',
        ])->validate();
        abort_unless((int) $row->version === (int) $data['version'], 409);
        $key = ['application_id' => $row->id, 'kind' => $data['kind']];
        $documents = DB::table('mobile_application_documents');
        if ($remove) {
            abort_unless($documents->where($key)->delete(), 404);
        } else {
            $file = $data['file'];
            $bytes = $file->get();
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $valid = match ($mime) {
                'application/pdf' => str_starts_with($bytes, '%PDF-') && str_contains(substr($bytes, -1024), '%%EOF'),
                'image/jpeg', 'image/png' => (@getimagesizefromstring($bytes)['mime'] ?? null) === $mime,
                default => false,
            };
            if (!$valid) {
                throw ValidationException::withMessages(['file' => 'Upload a valid JPEG, PNG or PDF.']);
            }
            $documents->updateOrInsert($key, [
                'mime' => $mime, 'ciphertext' => Crypt::encryptString($bytes),
            ]);
        }
        self::record($row, $user->id, 'draft');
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
            $user = User::lockForUpdate()->findOrFail($target);
            $row = DB::table('mobile_applications')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row && in_array($row->status, self::PENDING, true)
                && (int) $row->version === (int) $data['version'] && $row->status !== $data['decision'], 409);
            if ($data['decision'] !== 'approved') {
                self::record($row, $actor->id, $data['decision'], $data['reason']);
                return;
            }
            $details = self::details($row);
            $emailConfirmed = hash_equals(ApplicantEmail::binding($user), (string) $row->email_binding);
            if ((!$row->phone_verified_at && !$emailConfirmed) || ($row->app === 'driver' && ($details['licence_expiry'] ?? '') < today()->toDateString())) {
                throw ValidationException::withMessages(['application' => 'Request changes for missing verification or an expired licence.']);
            }
            $access->decide($actor, $target, $row->app, [
                'version' => $data['access_version'], 'action' => 'grant', 'reason' => $data['reason'],
                'branch_id' => $data['branch_id'], 'confirm_link' => 1,
                'partner_organization' => $row->kind === 'partner' ? $details['organization'] : null,
            ] + $details, true);
        }, 3);
    }
}
