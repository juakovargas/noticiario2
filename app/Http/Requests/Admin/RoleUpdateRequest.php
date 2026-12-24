<?php

namespace App\Http\Requests\Admin;

use App\Support\PrivilegeGuard;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RoleUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return ($this->user()?->can('roles.update') ?? false)
            && PrivilegeGuard::canManageRole($this->user(), $this->route('role'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $roleId = $this->route('role')?->id;

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('roles', 'name')->ignore($roleId)],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
        ];
    }

    public function after(): array
    {
        return [
            fn (Validator $validator) => PrivilegeGuard::validateGrants(
                $validator,
                $this->user(),
                [],
                (array) $this->input('permissions', []),
            ),
        ];
    }
}
