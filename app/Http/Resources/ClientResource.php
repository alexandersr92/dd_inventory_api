<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientResource extends JsonResource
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
            'name' => $this->name,
            'cedula_ruc' => $this->cedula_ruc,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'city' => $this->city,
            'state' => $this->state,
            'country' => $this->country,
            'status' => $this->is_active,
            'wholesaler' => $this->wholesaler,
            'wholesale_tier_id' => $this->wholesale_tier_id,
            'wholesale_tier' => $this->whenLoaded('wholesaleTier', fn () => $this->wholesaleTier?->only(['id','name','code','is_active'])),
            'has_credit' => true,
            'notes' => $this->notes,
            'stores' => $this->stores,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
