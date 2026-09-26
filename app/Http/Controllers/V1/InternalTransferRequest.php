<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1;

use Illuminate\Foundation\Http\FormRequest;

final class InternalTransferRequest extends FormRequest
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
            'destination_account_id' => ['required', 'uuid'],
            'amount.currency' => ['required', 'string', 'size:3'],
            'amount.amount_minor' => ['required', 'integer', 'min:1'],
            'reference' => ['required', 'string', 'min:1', 'max:128'],
        ];
    }
}
