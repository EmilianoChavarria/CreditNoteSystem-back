<?php

namespace App\Http\Requests\ReturnOrders;

use Illuminate\Foundation\Http\FormRequest;

class UpdateReturnOrderDiscountInput extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'discountAmount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'discountReason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $amount = (float) $this->input('discountAmount', 0);
            $reason = trim((string) $this->input('discountReason', ''));

            if ($amount > 0 && $reason === '') {
                $validator->errors()->add('discountReason', 'El motivo del descuento es obligatorio.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'discountAmount.numeric' => 'El descuento debe ser un valor numérico.',
            'discountAmount.min'     => 'El descuento no puede ser negativo.',
            'discountReason.max'     => 'El motivo del descuento no puede exceder 255 caracteres.',
        ];
    }
}
