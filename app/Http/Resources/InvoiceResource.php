<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {

        
        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number,
            'invoice_date' => $this->invoice_date,
            'invoice_status' => $this->invoice_status,
            'is_draft' => $this->invoice_status === 'draft',
            'converted_at' => $this->converted_at,
            'client_id' => $this->client_id,
            'client_name' => $this->client_name,
            'client_cedula_ruc' => $this->client->cedula_ruc ?? null,
            'total_items' => $this->total,
            'discount' => $this->discount,
            'tax' => $this->tax,
            'grand_total' => $this->grand_total,
            'method' => $this->payment_method,
            'payment_metadata' => $this->payment_metadata,
            'invoice_note' => $this->invoice_note,
            'invoice_type' => $this->invoice_type,
            'seller_id' => $this->seller_id ?? null,
            'seller' => $this->seller->name ?? null,
            'invoice_details' => $this->invoiceDetails->map(function($invoiceDetail) use ($request) {
                return [
                    'id' => $invoiceDetail->id,
                    'item_type' => $invoiceDetail->item_type ?? 'product',
                    'description' => $invoiceDetail->description,
                    'product_id' => $invoiceDetail->product_id,
                    'sku' => $invoiceDetail->product->sku ?? null,
                    'barcode' => $invoiceDetail->product->barcode ?? null,
                    'product_name' => $invoiceDetail->item_type === 'free' ? ($invoiceDetail->description ?? 'Concepto libre') : ($invoiceDetail->product->name ?? null),
                    'inventory_id' => $invoiceDetail->inventory_id,
                    'quantity' => $invoiceDetail->quantity,
                    'price' => $invoiceDetail->price,
                    'cost' => $request->user()?->hasPermissionTo('product.cost.view') || $request->user()?->hasPermissionTo('product.cost.update') ? $invoiceDetail->cost : null,
                    'total' => $invoiceDetail->total,
                    'discount' => $invoiceDetail->discount,
                    'tax' => $invoiceDetail->tax,
                    'grand_total' => $invoiceDetail->grand_total,
                    'sort_order' => $invoiceDetail->sort_order,
                    'price_tier' => $invoiceDetail->price_tier ?? 'retail',
                    'promotion_id' => $invoiceDetail->promotion_id,
                    'pricing_snapshot' => $invoiceDetail->pricing_snapshot,
                ];
            })->toArray(),
        ];
    }
}
