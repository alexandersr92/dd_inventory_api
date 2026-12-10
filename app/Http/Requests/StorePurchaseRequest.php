<?php

namespace App\Http\Requests;

use App\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePurchaseRequest extends FormRequest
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
        $organizationId = $this->user()->organization_id;

        return [
        
            'store_id' => 'required|uuid|exists:stores,id',
            'supplier_id' => 'nullable|uuid|exists:suppliers,id',
            'inventory_id' => 'required|uuid|exists:inventories,id',
            'total' => 'required|numeric',
            'purchase_date' => 'required|date',
            'invoice_number' => 'nullable|string|max:255',
            'purchase_note' => 'nullable|string',
            'total_items' => 'required|numeric',
            'products' => 'required|array',
            'products.*.category_id' => ['nullable', 'uuid', Rule::exists('categories', 'id')->where('organization_id', $organizationId)],
            'products.*.brand_id' => ['nullable', 'uuid', Rule::exists('brands', 'id')->where('organization_id', $organizationId)],
            'products.*.category_name' => ['bail', 'nullable', 'string', function ($attribute, $value, $fail) {
                if (!Category::isValidImportPath($value)) {
                    $fail('Cada nivel de la categoría debe tener un nombre de hasta 255 caracteres.');
                }
            }],
            'products.*.brand_name' => 'nullable|string|max:255',
        ];
    }
}
