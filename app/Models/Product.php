<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Uuids;
use App\Traits\Multitenantable;

class Product extends Model
{
    use Uuids;
    use HasFactory;
    use Multitenantable;

    protected $guarded = [];

    protected $fillable = [
        'name',
        'barcode',
        'sku',
        'unit_of_measure',
        'image',
        'description',
        'cost',
        'price',
        'wholesale_price',
        'min_stock',
        'status',
        'organization_id',
        'category_id',
        'brand_id',
    ];

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    public function tags()
    {
        return $this->belongsToMany(Tag::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }


    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function meta()
    {
        return $this->hasMany(ProductMeta::class);
    }

    public function suppliers()
    {
        return $this->belongsToMany(Supplier::class);
    }

    public function inventoryDetails()
    {
        return $this->hasMany(InventoryDetail::class);
    }

    public function purchaseDetails()
    {
        return $this->hasMany(PurchaseDetail::class);
    }

    public function promotions()
    {
        return $this->hasMany(Promotion::class, 'buy_product_id');
    }
}
