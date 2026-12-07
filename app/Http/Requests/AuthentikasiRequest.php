<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AuthentikasiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'max:255', 'email'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }
}