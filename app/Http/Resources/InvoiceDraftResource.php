<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

class InvoiceDraftResource extends InvoiceResource
{
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + [
            'store_id' => $this->store_id,
            'client' => $this->whenLoaded('client'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'reference_name' => data_get($this->payment_metadata, 'draft.reference_name'),
            'is_credit' => (bool) data_get($this->payment_metadata, 'draft.is_credit', false),
            'sell_type' => data_get($this->payment_metadata, 'draft.sell_type'),
            'invoice_expiration' => data_get($this->payment_metadata, 'draft.invoice_expiration'),
            'draft_version' => data_get($this->payment_metadata, 'draft.version'),
        ];
    }
}
