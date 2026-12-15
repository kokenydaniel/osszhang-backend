<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // No unique:users rules here on purpose: a duplicate e-mail
        // must get the same generic waitlist answer as a new one, so
        // the endpoint never reveals whether an account exists.
        return [
            'first_name' => 'required_without:name|nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'name' => 'required_without:first_name|nullable|string|max:255',
            'username' => ['nullable', 'string', 'min:3', 'max:32', 'regex:/^[a-z0-9_]+$/'],
            'email' => ['required', 'email', 'max:255'],
            'password' => 'required|string|min:12|confirmed',
            'household_name' => 'required|string|max:255',
        ];
    }
}
