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
        return [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'username' => ['nullable', 'string', 'min:3', 'max:32', 'regex:/^[a-z0-9_]+$/', 'unique:users,username'],
            'email' => ['required_without:username', 'nullable', 'email', 'max:255', 'unique:users,email'],
            'password' => 'required|string|min:12|confirmed',
            'household_name' => 'required|string|max:255',
        ];
    }
}
