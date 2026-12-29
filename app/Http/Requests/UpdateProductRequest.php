<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sku' => ['string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'name' => ['string', 'max:255'],
            'description' => ['nullable', 'string'],
            'cost' => ['numeric'],
            'price' => ['numeric'],
            'wholesale_price' => ['nullable', 'numeric', 'min:0'],
            'min_stock' => ['numeric'],
            'unit_of_measure' => ['string', 'max:255'],
            'inventory' => ['nullable', 'string'],
            'update_all_inventories' => ['nullable', 'boolean'],
            'category_id' => ['nullable', 'uuid', 'exists:categories,id'],
            'brand_id' => ['nullable', 'uuid', 'exists:brands,id'],
            'suppliers' => ['nullable'],
            'categories' => ['nullable'],
            'tags' => ['nullable'],
        ];
    }
}
