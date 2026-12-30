<?php

namespace Modules\Cargo\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Cargo\Entities\Staff;

class StaffRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $email_validation = 'required|max:50|email|unique:users,email';
        $password_validation = 'string|min:6';
        if ($this->isMethod('put') || $this->isMethod('patch')) {
            $user_id = Staff::where('id',$this->route('staff'))->pluck('user_id')->first();
            $email_validation = ['required', 'max:50', 'email', \Illuminate\Validation\Rule::unique('users', 'email')->ignore($user_id)];
            $password_validation = 'nullable|' . $password_validation;
        } else {
            $password_validation = 'required|' . $password_validation;
        }
        return [
            'name' => 'required|string|min:3|max:50',
            'email' => $email_validation,
            'password' => $password_validation,
            'responsible_mobile' => 'required|min:5',
            'country_code' => 'required',
            // 'role_id'   => 'required',
            'branch_id' => 'required|integer|exists:branches,id',
            'branch_ids' => 'nullable|array',
            'branch_ids.*' => 'integer|distinct|exists:branches,id',
            'can_collect_payments' => 'required|boolean',
        ];
    }

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }
}
