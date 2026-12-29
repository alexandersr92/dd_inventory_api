<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class ProductCollection extends ResourceCollection
{
    /**
     * Transform the resource collection into an array.
     *
     * @return array<int|string, mixed>
     */
    public function toArray(Request $request): array
    {
        // FIXME: N+1 Query problem - debería usar eager loading con with(['tags', 'categories', 'inventoryDetails'])
        return $this->collection->map(function ($product) {

            $tags = $product->tags->map(function ($tag) {
                return [
                    'id' => $tag->id,
                    'name' => $tag->name,
                ];
            });

            $categories = $product->categories->map(function ($category) {
                return [
                    'id' => $category->id,
                    'name' => $category->name,
                ];
            });

            $inventory = $product->inventoryDetails->map(function ($inventory) {
                return [
                    'id' => $inventory->id,
                    'quantity' => $inventory->quantity,
                    'inventory_id' => $inventory->inventory_id,
                 
                ];
            });

            $totalStock = $product->inventoryDetails->sum('quantity');
         
            $imageURL = env('APP_URL') . '/storage'  . '/' . $product->image;
            return [
                'id' => $product->id,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'name' => $product->name,
                'image' =>  $product->image ? $imageURL : null,
                'cost' => $request->user()?->hasPermissionTo('product.cost.view') || $request->user()?->hasPermissionTo('product.cost.update') ? $product->cost : null,
                'price' => $product->price,
                'stock' =>  $totalStock,
                'min_stock' => $product->min_stock,
                'unit_of_measure' => $product->unit_of_measure,
                'categories' => $categories,
                'tags' => $tags,
                'inventory' => $inventory,
            ];
        })->toArray();
    }
}
