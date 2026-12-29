<?php

namespace App\Models;

use App\Traits\Uuids;
use Illuminate\Database\Eloquent\Model;

class WholesalePriceRule extends Model
{
    use Uuids;
    protected $fillable = ['organization_id','wholesale_tier_id','product_id','type','value','scope','location_key','store_id','inventory_id'];
    protected $casts = ['value' => 'decimal:2'];
}
