<?php

namespace App\Modules\Finance\Http;

use App\Modules\Finance\Models\RuleSetting;
use App\Modules\Governance\EffectivePermissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SubmitPaymentRequest extends FormRequest
{
    /** Objek milik orang lain dijawab 404 agar keberadaannya tidak bocor. */
    public function authorize(): bool
    {
        abort_unless(Gate::allows('view', $this->route('invoice')), 404);

        return Gate::allows('pay', $this->route('invoice'));
    }

    public function rules(): array
    {
        return [
            'proof' => ['required', 'file', 'max:'.RuleSetting::int('payment_proof.max_kb')],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            'transferred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.EffectivePermissions::today()],
            'bank_reference' => ['nullable', 'string', 'max:64'],
        ];
    }
}
