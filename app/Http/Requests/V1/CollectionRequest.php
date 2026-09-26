<?php

declare(strict_types=1);

namespace App\Http\Requests\V1;

use Illuminate\Foundation\Http\FormRequest;

final class CollectionRequest extends FormRequest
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
            'destination_account_id' => ['required', 'uuid'],
            'amount.currency' => ['required', 'string', 'size:3'],
            'amount.amount_minor' => ['required', 'integer', 'min:1'],
            'payer_reference' => ['required', 'string', 'min:4', 'max:64'],
            'reference' => ['required', 'string', 'min:1', 'max:128'],
        ];
    }
}
