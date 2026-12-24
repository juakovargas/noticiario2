<?php

namespace App\Http\Requests\Admin;

use App\Support\PrivilegeGuard;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UserUpdateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return ($this->user()?->can('users.update') ?? false)
            && PrivilegeGuard::canManageUser($this->user(), $this->route('user'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $userId = $this->route('user')?->id;

        $locales = ['en', 'es', 'fr'];

        if (Schema::hasTable('languages')) {
            $codes = \App\Models\Language::query()->where('is_active', true)->pluck('code')->all();
            if (! empty($codes)) {
                $locales = $codes;
            }
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'is_active' => ['required', 'boolean'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', 'exists:roles,name'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', 'exists:permissions,name'],
            'preferred_locale' => ['nullable', 'string', Rule::in($locales)],
            'timezone' => ['nullable', 'string', 'max:100', 'timezone'],
            'date_format' => ['nullable', Rule::in(['locale_default', 'dd/mm/yyyy', 'yyyy-mm-dd', 'mm/dd/yyyy'])],
            'time_format' => ['nullable', Rule::in(['24h', '12h'])],
            'manager_id' => ['nullable', 'integer', 'exists:users,id', 'different:user'],
            'profile_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_avatar' => ['nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            fn (Validator $validator) => PrivilegeGuard::validateGrants(
                $validator,
                $this->user(),
                (array) $this->input('roles', []),
                (array) $this->input('permissions', []),
            ),
        ];
    }
}
