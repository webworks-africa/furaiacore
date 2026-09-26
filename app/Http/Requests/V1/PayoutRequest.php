<?php

declare(strict_types=1);

namespace App\Http\Requests\V1;

use Illuminate\Foundation\Http\FormRequest;

final class PayoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source_account_id' => ['required', 'uuid'],
            'amount.currency' => ['required', 'string', 'size:3'],
            'amount.amount_minor' => ['required', 'integer', 'min:1'],
            'beneficiary_reference' => ['required', 'string', 'min:1', 'max:128'],
            'reference' => ['required', 'string', 'min:1', 'max:128'],
            'destination' => ['required', 'array'],
            'destination.kind' => ['required', 'string', 'in:MOBILE, BANK, CARD'],
            'destination.account_number' => ['required', 'string', 'min:4', 'max:64'],
            'destination.account_name' => ['required', 'string', 'min:2', 'max:128'],
        ];
    }
}
