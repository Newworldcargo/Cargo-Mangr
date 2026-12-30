<?php

namespace Modules\Cargo\Http\Helpers;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Services\ProfileIdentity;

class UserRegistrationHelper
{
    private User $user;

    public function __construct($id = null)
    {
        // An explicitly missing profile link must not create another login.
        $this->user = func_num_args() === 0 ? new User() : User::findOrFail($id);
    }

    public static function updateProfile(Model $profile, array $data): array
    {
        return DB::transaction(function () use ($profile, $data) {
            $user = User::lockForUpdate()->findOrFail($profile->user_id);
            $current = $profile->newQuery()->lockForUpdate()->findOrFail($profile->getKey());
            abort_if((int) $current->user_id !== (int) $user->id, 409, 'Profile link changed. Refresh and retry.');

            if (filled($data['password'] ?? null) || ($data['email'] ?? $user->email) !== $user->email) {
                app(ProfileIdentity::class)->assertDedicated(get_class($profile), collect([$user]));
            }

            return (new self($user->id))->NewUser($data);
        });
    }

    public function NewUser($data, $roles = null, $permissions = null)
    {
        $user = $this->user;
        if ($user->exists) {
            // Profile edits must never reclassify the central login.
            unset($data['role']);
        }
        $changePassword = filled($data['password'] ?? null);
        if (!$changePassword && !$user->exists) {
            throw ValidationException::withMessages(['password' => 'A password is required.']);
        }
        if ($changePassword) {
            $data['password'] = Hash::make($data['password']);
            $user->setRememberToken(hash('sha256', Str::random(60)));
        } else {
            unset($data['password']);
        }
        $user->fill($data);

        $response = array();
		$response['success'] = true;
		$response['error_msg'] = '';
		try{
			if(!$user->save()){
				throw new \Exception();
			}
			$response['user'] = $user;


            if(isset($data['image']) && $data['image'] != null){
                if($user->role == 0  ){
                    $user->syncFromMediaLibraryRequest($data['image'])->toMediaCollection('avatar');
                }
            }

		}catch(\Exception $e){
			$response['success'] = false;
			$response['error_msg'] = "UserRegestirationHelper: ".$e->getMessage();
		}

		return $response;
	}

	public function setApiTokenGenerator(){
		$token = Str::random(60);
		$this->user->remember_token = hash('sha256', $token);
		if($this->user->save())
		{
			return $this->user->remember_token;
		}
	}

}