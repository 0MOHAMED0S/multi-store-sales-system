<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $items = $this->input('items');

        if (is_array($items)) {
            $normalized = array_map(
                static fn (mixed $item): mixed => is_string($item) ? strtolower(trim($item)) : $item,
                $items,
            );

            $this->merge(['items' => array_values($normalized)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'store_id' => ['prohibited'],
            'store_code' => ['prohibited'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*' => ['required', 'string', 'min:1', 'max:64', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'store_id.prohibited' => 'Store is resolved strictly from the authenticated employee account.',
            'store_code.prohibited' => 'Store is resolved strictly from the authenticated employee account.',
            'items.*.distinct' => 'Duplicate piece codes are not allowed in the same invoice.',
        ];
    }
}
