<?php

namespace App\Http\Requests\Household;

use App\Support\AccessControl;
use App\Support\Username;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $role = $this->input('role');
        if ($role === 'viewer') {
            $role = 'reader';
        }

        $this->merge([
            'username' => Username::normalize($this->input('username', '')),
            'role' => $role,
        ]);
    }

    public function rules(): array
    {
        return [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'username' => ['required', 'string', 'min:3', 'max:32', 'regex:/^[a-z0-9_]+$/', 'unique:users,username'],
            'password' => 'required|string|min:12',
            'role' => 'required|string|in:admin,editor,reader,partial',
            'permissions' => 'required|array',
            'permissions.*' => ['string', Rule::in(AccessControl::MODULES)],
        ];
    }

    public function messages(): array
    {
        return [
            'username.unique' => 'Ez a felhasználónév már foglalt.',
            'username.regex' => 'A felhasználónév csak kisbetűt, számot és aláhúzást tartalmazhat.',
        ];
    }
}
