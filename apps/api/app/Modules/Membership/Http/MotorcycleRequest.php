<?php

namespace App\Modules\Membership\Http;

use Illuminate\Foundation\Http\FormRequest;

class MotorcycleRequest extends FormRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'variant' => [$required, 'required', 'string', 'max:80'],
            'year' => [$required, 'required', 'integer', 'min:2000', 'max:'.(now()->year + 1)],
            'color' => ['sometimes', 'nullable', 'string', 'max:50'],
            'modification' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
