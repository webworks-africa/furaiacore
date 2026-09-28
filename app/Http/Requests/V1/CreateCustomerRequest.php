<?php

declare(strict_types=1);

namespace App\Http\Requests\V1;

use Illuminate\Foundation\Http\FormRequest;

final class CreateCustomerRequest extends FormRequest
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
            'identity_ref' => ['required', 'string', 'min:4', 'max:128'],
            'currency' => ['required', 'string', 'size:3'],
            'product_code' => ['required', 'string', 'min:2', 'max:64'],
        ];
    }
}
