<?php

namespace App\Modules\Membership\Http;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'full_name' => ['sometimes', 'required', 'string', 'max:150'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
